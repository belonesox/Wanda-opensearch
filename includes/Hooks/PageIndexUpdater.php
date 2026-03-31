<?php

namespace MediaWiki\Extension\Wanda\Hooks;

use MediaWiki\Extension\Wanda\EmbeddingGenerator;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use UploadBase;
use WikiPage;

class PageIndexUpdater {
	/** @var string */
	private static $esHost;
	/** @var string */
	private static $indexName;
	/** @var string */
	private static $llmModel;
	/** @var string */
	private static $llmEmbeddingModel;
	/** @var string */
	private static $llmProvider;
	/** @var string */
	private static $llmApiKey;
	/** @var string */
	private static $llmApiEndpoint;
	/** @var int */
	private static $timeout;

	/** @var string */
	private static $searchBackend = 'unknown'; // opensearch | elasticsearch | unknown

	/**
	 * Initializes Elasticsearch/OpenSearch settings from MediaWiki config.
	 *
	 * @return void
	 */
	public static function initialize() {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		self::$esHost = $config->get( 'WandaLLMElasticsearchUrl' ) ?? "http://localhost:9200";

		self::$llmProvider = strtolower( $config->get( 'WandaLLMProvider' ) ?? 'ollama' );
		self::$llmModel = $config->get( 'WandaLLMModel' ) ?? 'gemma:2b';
		self::$llmEmbeddingModel = $config->get( 'WandaLLMEmbeddingModel' ) ?? self::$llmModel;
		self::$llmApiKey = $config->get( 'WandaLLMApiKey' ) ?? '';
		self::$llmApiEndpoint = $config->get( 'WandaLLMApiEndpoint' ) ?? 'http://ollama:11434/api/';
		self::$timeout = $config->get( 'WandaLLMTimeout' ) ?? 30;

		self::$searchBackend = self::detectSearchBackend();
		wfDebugLog( 'Wanda', "Detected search backend: " . self::$searchBackend );

		self::$indexName = self::detectOrCreateElasticsearchIndex();

		if ( !self::$indexName ) {
			wfDebugLog( 'Wanda', "No valid search index found. Skipping indexing." );
		}
	}

	/**
	 * Detect search backend type.
	 *
	 * @return string opensearch|elasticsearch|unknown
	 */
	private static function detectSearchBackend() {
		$ch = curl_init( self::$esHost );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 5 );

		$response = curl_exec( $ch );
		$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curlError = curl_error( $ch );
		curl_close( $ch );

		if ( $curlError || $httpCode !== 200 || !$response ) {
			wfDebugLog(
				'Wanda',
				"Failed to detect search backend. HTTP: $httpCode, cURL: $curlError, response: " .
				substr( (string)$response, 0, 500 )
			);
			return 'unknown';
		}

		$data = json_decode( $response, true );
		if ( !is_array( $data ) ) {
			wfDebugLog( 'Wanda', "Failed to decode backend detection response as JSON" );
			return 'unknown';
		}

		$tagline = strtolower( $data['tagline'] ?? '' );
		$distribution = strtolower( $data['version']['distribution'] ?? '' );

		if (
			strpos( $tagline, 'opensearch' ) !== false ||
			strpos( $distribution, 'opensearch' ) !== false
		) {
			return 'opensearch';
		}

		if ( isset( $data['version']['number'] ) ) {
			return 'elasticsearch';
		}

		return 'unknown';
	}

	/**
	 * Detects or creates a search index dynamically.
	 *
	 * @return string|null
	 */
	private static function detectOrCreateElasticsearchIndex() {
		$ch = curl_init( self::$esHost . "/_cat/indices?v&format=json" );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 10 );

		$response = curl_exec( $ch );
		$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curlError = curl_error( $ch );
		curl_close( $ch );

		if ( $curlError ) {
			wfDebugLog( 'Wanda', "Failed to retrieve indices: cURL error: " . $curlError );
			return self::createElasticsearchIndex();
		}

		if ( $httpCode !== 200 ) {
			wfDebugLog( 'Wanda', "Failed to retrieve indices. HTTP code: " . $httpCode . ", response: " . $response );
			return self::createElasticsearchIndex();
		}

		$indices = json_decode( $response, true );
		if ( !$indices || !is_array( $indices ) ) {
			wfDebugLog( 'Wanda', "Failed to parse indices list JSON. Response: " . substr( (string)$response, 0, 500 ) );
			return self::createElasticsearchIndex();
		}

		// Filter indices related to Wanda content
		$validIndices = array_filter( $indices, static function ( $index ) {
			return isset( $index['index'] ) && strpos( $index['index'], 'mediawiki_content_' ) === 0;
		} );

		// Sort by index creation order and return the most recent one
		usort( $validIndices, static function ( $a, $b ) {
			return strcmp( $b['index'], $a['index'] );
		} );

		$selectedIndex = $validIndices[0]['index'] ?? null;

		if ( !$selectedIndex ) {
			wfDebugLog( 'Wanda', "No valid mediawiki_content_* index found. Creating a new one." );
			return self::createElasticsearchIndex();
		}

		if ( !self::verifyIndexMapping( $selectedIndex ) ) {
			wfDebugLog( 'Wanda', "Existing index '$selectedIndex' has invalid mapping. Creating a new one." );
			return self::createElasticsearchIndex();
		}

		wfDebugLog( 'Wanda', "Using existing compatible index: " . $selectedIndex );
		return $selectedIndex;
	}

	/**
	 * Build index mapping depending on backend.
	 *
	 * @param int $dimensions
	 * @return array
	 */
	private static function buildIndexMapping( $dimensions ) {
		$baseProperties = [
			"title" => [ "type" => "text" ],
			"content" => [ "type" => "text" ],
			"content_chunks" => [ "type" => "text" ]
		];

		if ( self::$searchBackend === 'opensearch' ) {
			return [
				"settings" => [
					"index" => [
						"knn" => true
					]
				],
				"mappings" => [
					"properties" => $baseProperties + [
						"content_vectors" => [
							"type" => "nested",
							"properties" => [
								"vector" => [
									"type" => "knn_vector",
									"dimension" => $dimensions
								],
								"chunk_index" => [ "type" => "integer" ]
							]
						]
					]
				]
			];
		}

		// Elasticsearch-compatible mapping
		return [
			"mappings" => [
				"properties" => $baseProperties + [
					"content_vectors" => [
						"type" => "nested",
						"properties" => [
							"vector" => [
								"type" => "dense_vector",
								"dims" => $dimensions,
								"index" => true,
								"similarity" => "cosine"
							],
							"chunk_index" => [ "type" => "integer" ]
						]
					]
				]
			]
		];
	}

	/**
	 * Creates a new search index if none exists.
	 *
	 * @return string|null
	 */
	private static function createElasticsearchIndex() {
		$newIndex = "mediawiki_content_" . time();

		wfDebugLog( 'Wanda', "Creating index with provider: " . self::$llmProvider );
		wfDebugLog( 'Wanda', "Creating index for backend: " . self::$searchBackend );

		$dimensions = EmbeddingGenerator::getDimensions( self::$llmProvider );
		wfDebugLog( 'Wanda', "Using embedding dimensions: $dimensions for provider: " . self::$llmProvider );

		$mapping = self::buildIndexMapping( $dimensions );

		$ch = curl_init( self::$esHost . "/$newIndex" );
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "PUT" );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $mapping ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 15 );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ "Content-Type: application/json" ] );

		$response = curl_exec( $ch );
		$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curlError = curl_error( $ch );
		curl_close( $ch );

		if ( $curlError ) {
			wfDebugLog( 'Wanda', "Failed to create index '$newIndex': cURL error: $curlError" );
			return null;
		}

		if ( $httpCode < 200 || $httpCode >= 300 ) {
			wfDebugLog(
				'Wanda',
				"Failed to create index '$newIndex': HTTP $httpCode, response: $response"
			);
			return null;
		}

		$decoded = json_decode( $response, true );
		if ( !is_array( $decoded ) || empty( $decoded['acknowledged'] ) ) {
			wfDebugLog(
				'Wanda',
				"Index creation for '$newIndex' was not acknowledged. Response: $response"
			);
			return null;
		}

		wfDebugLog(
			'Wanda',
			"Created new index: $newIndex with embedding dimensions: $dimensions. Response: $response"
		);

		if ( !self::verifyIndexMapping( $newIndex ) ) {
			wfDebugLog( 'Wanda', "Index '$newIndex' has invalid mapping after creation. Refusing to use it." );
			return null;
		}

		return $newIndex;
	}

	/**
	 * Verifies the index mapping is compatible with the current backend.
	 *
	 * @param string $indexName
	 * @return bool
	 */
	private static function verifyIndexMapping( $indexName ) {
		$ch = curl_init( self::$esHost . "/$indexName/_mapping" );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 5 );

		$response = curl_exec( $ch );
		$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curlError = curl_error( $ch );
		curl_close( $ch );

		if ( $curlError || $httpCode !== 200 || !$response ) {
			wfDebugLog(
				'Wanda',
				"Failed to verify mapping for '$indexName'. HTTP: $httpCode, cURL: $curlError, response: " .
				substr( (string)$response, 0, 500 )
			);
			return false;
		}

		$mapping = json_decode( $response, true );
		if ( !is_array( $mapping ) ) {
			wfDebugLog( 'Wanda', "Invalid mapping JSON for '$indexName'" );
			return false;
		}

		$props = $mapping[$indexName]['mappings']['properties'] ?? null;
		if ( !is_array( $props ) ) {
			wfDebugLog( 'Wanda', "Missing mappings.properties for '$indexName'" );
			return false;
		}

		$contentVectors = $props['content_vectors'] ?? null;
		if ( !is_array( $contentVectors ) ) {
			wfDebugLog( 'Wanda', "Missing content_vectors mapping in '$indexName'" );
			return false;
		}

		if ( ( $contentVectors['type'] ?? '' ) !== 'nested' ) {
			wfDebugLog( 'Wanda', "content_vectors is not nested in '$indexName'" );
			return false;
		}

		$vectorType = $contentVectors['properties']['vector']['type'] ?? '';

		if ( self::$searchBackend === 'opensearch' ) {
			if ( $vectorType !== 'knn_vector' ) {
				wfDebugLog( 'Wanda', "OpenSearch index '$indexName' has wrong vector type: $vectorType" );
				return false;
			}
		} else {
			if ( $vectorType !== 'dense_vector' ) {
				wfDebugLog( 'Wanda', "Elasticsearch index '$indexName' has wrong vector type: $vectorType" );
				return false;
			}
		}

		return true;
	}

	/**
	 * Updates or adds a wiki page's content to the search index.
	 *
	 * @param Title $title
	 * @param WikiPage $wikiPage
	 * @return void
	 */
	public static function updateIndex( Title $title, WikiPage $wikiPage ) {
		self::initialize();

		if ( !self::$indexName ) {
			wfDebugLog( 'Wanda', "Skipping indexing due to missing index." );
			return;
		}

		$content = $wikiPage->getContent();
		if ( !$content ) {
			wfDebugLog( 'Wanda', "Skipping indexing for empty content: " . $title->getPrefixedText() );
			return;
		}

		$text = $content->getTextForSearchIndex( $content );
		$pdfText = self::extractTextFromPDF( $title );
		$fullText = trim( $text . "\n" . $pdfText );

		// Chunk the text semantically
		$chunks = EmbeddingGenerator::chunkText( $fullText, 5000 );
		$logMsg = "[WANDA INDEXING] Split " . $title->getPrefixedText() . " into " . count( $chunks ) . " chunks";
		wfDebugLog( 'Wanda', $logMsg );

		// Generate embeddings for each chunk
		$embeddings = EmbeddingGenerator::generateBatch(
			$chunks,
			self::$llmProvider,
			self::$llmApiKey,
			self::$llmApiEndpoint,
			self::$llmEmbeddingModel,
			self::$timeout
		);

		$document = [
			"title" => $title->getPrefixedText(),
			"content" => $fullText,
			"content_chunks" => $chunks
		];

		if ( !empty( $embeddings ) ) {
			// Format embeddings for nested structure
			$vectorObjects = [];
			foreach ( $embeddings as $index => $embedding ) {
				$vectorObjects[] = [
					"vector" => $embedding,
					"chunk_index" => $index
				];
			}
			$document['content_vectors'] = $vectorObjects;
			wfDebugLog(
				'Wanda',
				"Generated " . count( $embeddings ) . " embeddings for: " . $title->getPrefixedText()
			);
		} else {
			wfDebugLog(
				'Wanda',
				"Failed to generate embeddings for: " . $title->getPrefixedText()
			);
		}

		$ch = curl_init( self::$esHost . "/" . self::$indexName . "/_doc/" . urlencode( $title->getPrefixedText() ) );
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "POST" );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, json_encode( $document ) );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_TIMEOUT, 15 );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, [ "Content-Type: application/json" ] );

		$response = curl_exec( $ch );
		$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		$curlError = curl_error( $ch );
		curl_close( $ch );

		if ( $curlError ) {
			wfDebugLog(
				'Wanda',
				"Failed to index page '" . $title->getPrefixedText() . "': cURL error: " . $curlError
			);
			return;
		}

		if ( $httpCode < 200 || $httpCode >= 300 ) {
			wfDebugLog(
				'Wanda',
				"Failed to index page '" . $title->getPrefixedText() . "': HTTP $httpCode, response: " . $response
			);
			return;
		}

		wfDebugLog( 'Wanda', "Indexed page: " . $title->getPrefixedText() . " Response: " . $response );
	}

	/**
	 * Extracts text from an attached PDF using pdftotext.
	 *
	 * @param Title $title
	 * @return string
	 */
	private static function extractTextFromPDF( Title $title ) {
		$fileRepo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
		$file = $fileRepo->findFile( $title );

		if ( !$file || $file->getMimeType() !== 'application/pdf' ) {
			return '';
		}

		$pdfPath = $file->getLocalRefPath();
		if ( !$pdfPath || !file_exists( $pdfPath ) ) {
			return '';
		}

		$output = [];
		exec( "pdftotext -layout " . escapeshellarg( $pdfPath ) . " -", $output );

		return implode( "\n", $output );
	}

	/**
	 * Generate embedding vector for text using configured provider
	 */
	private static function generateEmbedding( $text ) {
		return EmbeddingGenerator::generate(
			$text,
			self::$llmProvider,
			self::$llmApiKey,
			self::$llmApiEndpoint,
			self::$llmEmbeddingModel,
			self::$timeout
		);
	}

	/**
	 * Hooks to trigger indexing.
	 */
	public static function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revision, $editResult ) {
		self::updateIndex( $wikiPage->getTitle(), $wikiPage );
	}

	/**
	 * Hook to index files upon upload completion.
	 *
	 * @param UploadBase $uploadBase The uploaded file object.
	 */
	public static function onUploadComplete( UploadBase $uploadBase ) {
		// The UploadComplete hook passes the File object when an upload finishes.
		// Maintain previous behavior: build a Title for the file and reindex it.
		$title = Title::makeTitleSafe( NS_FILE, $uploadBase->getTitle() );
		if ( !$title ) {
			return;
		}
		self::updateIndex( $title, new WikiPage( $title ) );
	}
}
