<?php

namespace MediaWiki\Extension\PDFCreator\Rest;

use LogicException;
use MediaWiki\Extension\PDFCreator\INamespaceExportService;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestInterface;
use MediaWiki\Rest\TokenAwareHandlerTrait;
use MediaWiki\Title\NamespaceInfo;
use Wikimedia\ParamValidator\ParamValidator;

class NamespaceExportWriteHandler extends NamespaceExportHandler {

	use TokenAwareHandlerTrait;

	/**
	 * @param INamespaceExportService $exportService
	 * @param NamespaceInfo $namespaceInfo
	 * @param string $operation
	 */
	public function __construct(
		INamespaceExportService $exportService,
		private readonly NamespaceInfo $namespaceInfo,
		string $operation
	) {
		parent::__construct( $exportService, $operation );
	}

	/** @inheritDoc */
	public function getBodyParamSettings(): array {
		$params = $this->getTokenParamDefinition();
		if ( $this->operation === 'start' ) {
			$params['namespaces'] = [
				self::PARAM_SOURCE => 'body',
				ParamValidator::PARAM_TYPE => 'array',
				ParamValidator::PARAM_REQUIRED => true
			];
		}
		return $params;
	}

	/** @inheritDoc */
	public function parseBodyData( RequestInterface $request ): ?array {
		$body = parent::parseBodyData( $request );
		if ( $this->operation === 'start' && ( $body['namespaces'] ?? null ) === 'all' ) {
			$body['namespaces'] = array_values( $this->namespaceInfo->getContentNamespaces() );
		}
		return $body;
	}

	/** @inheritDoc */
	public function execute() {
		$this->checkPermission();
		$this->validateToken();
		$params = $this->getValidatedParams();
		switch ( $this->operation ) {
			case 'start':
				$body = $this->getValidatedBody();
				$namespaces = $body['namespaces'];
				if ( !$namespaces || !array_is_list( $namespaces ) ) {
					throw new HttpException( 'Select at least one content namespace.', 400 );
				}
				$contentNamespaces = $this->namespaceInfo->getContentNamespaces();
				foreach ( $namespaces as $namespace ) {
					if ( !is_int( $namespace ) || !in_array( $namespace, $contentNamespaces, true ) ) {
						throw new HttpException( 'Only integer content namespace IDs are accepted.', 400 );
					}
				}
				$namespaces = array_values( array_unique( $namespaces ) );
				sort( $namespaces, SORT_NUMERIC );
				return $this->jsonResponse(
					$this->exportService->start( $namespaces, $this->getAuthority()->getUser() ), 202
				);
			case 'cancel':
				return $this->jsonResponse( $this->exportService->cancel( $params['exportId'] ), 202 );
			case 'cancel-namespace':
				return $this->jsonResponse(
					$this->exportService->cancelNamespace( $params['exportId'], $params['namespaceId'] ), 202
				);
			case 'delete':
				$this->exportService->delete( $params['exportId'] );
				$response = $this->getResponseFactory()->createNoContent();
				$response->setHeader( 'Cache-Control', 'private, no-store' );
				return $response;
			case 'delete-namespace':
				$this->exportService->deleteNamespace( $params['exportId'], $params['namespaceId'] );
				$response = $this->getResponseFactory()->createNoContent();
				$response->setHeader( 'Cache-Control', 'private, no-store' );
				return $response;
			default:
				throw new LogicException( 'Unknown namespace export write operation.' );
		}
	}
}
