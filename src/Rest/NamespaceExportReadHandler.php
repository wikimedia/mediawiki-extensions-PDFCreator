<?php

namespace MediaWiki\Extension\PDFCreator\Rest;

use LogicException;
use MediaWiki\Extension\PDFCreator\INamespaceExportService;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\Stream;

class NamespaceExportReadHandler extends NamespaceExportHandler {

	public function __construct( INamespaceExportService $exportService, string $operation ) {
		parent::__construct( $exportService, $operation );
	}

	/** @inheritDoc */
	public function needsWriteAccess() {
		return false;
	}

	/** @inheritDoc */
	public function execute() {
		$this->checkPermission();
		$params = $this->getValidatedParams();
		switch ( $this->operation ) {
			case 'list':
				return $this->jsonResponse( [ 'exports' => $this->exportService->listExports() ] );
			case 'status':
				return $this->jsonResponse( $this->exportService->getExport( $params['exportId'] ) );
			case 'archive':
				return $this->fileResponse(
					$this->exportService->getArchive( $params['exportId'], $params['fileId'] ),
					'application/zip',
					'export.zip'
				);
			case 'log':
				return $this->fileResponse(
					$this->exportService->getLog( $params['exportId'] ),
					'text/plain; charset=utf-8',
					'export.log'
				);
			case 'namespace-log':
				return $this->fileResponse(
					$this->exportService->getNamespaceLog( $params['exportId'], $params['namespaceId'] ),
					'text/plain; charset=utf-8',
					'namespace-export.log',
					$params['namespaceId']
				);
			default:
				throw new LogicException( 'Unknown namespace export read operation.' );
		}
	}

	/**
	 * @param array{path:string,filename:string} $file
	 * @param string $contentType
	 * @param string $fallbackFilename
	 * @return Response
	 */
	private function fileResponse(
		array $file,
		string $contentType,
		string $fallbackFilename,
		?int $namespaceId = null
	): Response {
		if ( !is_file( $file['path'] ) ) {
			throw new HttpException( 'Export file does not exist.', 404 );
		}
		$handle = fopen( $file['path'], 'rb' );
		if ( $handle === false ) {
			throw new HttpException( 'Export file could not be opened.', 500 );
		}
		if ( $namespaceId !== null ) {
			$filteredHandle = fopen( 'php://temp', 'w+b' );
			if ( $filteredHandle === false ) {
				fclose( $handle );
				throw new HttpException( 'Namespace export log could not be prepared.', 500 );
			}
			$line = fgets( $handle );
			while ( $line !== false ) {
				$entry = json_decode( $line, true );
				if ( is_array( $entry ) && isset( $entry['namespaceId'] ) &&
					(int)$entry['namespaceId'] === $namespaceId
				) {
					fwrite( $filteredHandle, $line );
				}
				$line = fgets( $handle );
			}
			fclose( $handle );
			rewind( $filteredHandle );
			$handle = $filteredHandle;
		}
		$stream = new Stream( $handle );
		$response = $this->getResponseFactory()->create();
		$response->setBody( $stream );
		$response->setHeader( 'Content-Type', $contentType );
		$response->setHeader( 'Content-Disposition',
			'attachment; filename="' . $fallbackFilename . '"; filename*=UTF-8\'\'' . rawurlencode( $file['filename'] )
		);
		$response->setHeader( 'Cache-Control', 'private, no-store' );
		$response->setHeader( 'X-Content-Type-Options', 'nosniff' );
		if ( $stream->getSize() !== null ) {
			$response->setHeader( 'Content-Length', (string)$stream->getSize() );
		}
		return $response;
	}
}
