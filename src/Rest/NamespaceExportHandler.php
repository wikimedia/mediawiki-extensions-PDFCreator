<?php

namespace MediaWiki\Extension\PDFCreator\Rest;

use MediaWiki\Extension\PDFCreator\INamespaceExportService;
use MediaWiki\Rest\Handler;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\Response;
use MediaWiki\Rest\Validator\Validator;
use Wikimedia\ParamValidator\ParamValidator;

abstract class NamespaceExportHandler extends Handler {

	public const RIGHT = 'pdfcreator-export-namespaces';

	/**
	 * @param INamespaceExportService $exportService
	 * @param string $operation
	 */
	public function __construct(
		protected readonly INamespaceExportService $exportService,
		protected readonly string $operation
	) {
	}

	/** @inheritDoc */
	public function validate( Validator $restValidator ) {
		$this->checkPermission();
		parent::validate( $restValidator );
	}

	protected function checkPermission(): void {
		if ( !$this->getAuthority()->isAllowed( self::RIGHT ) ) {
			throw new HttpException( 'Namespace export administration is not permitted.', 403 );
		}
		if ( !$this->exportService->isEnabled() ) {
			throw new HttpException( 'Namespace exports are disabled.', 404 );
		}
	}

	/** @inheritDoc */
	public function getParamSettings() {
		$params = [];
		if ( !in_array( $this->operation, [ 'start', 'list', 'sources' ], true ) ) {
			$params['exportId'] = [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true
			];
		}
		if ( $this->operation === 'archive' ) {
			$params['fileId'] = [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true
			];
		}
		if ( in_array( $this->operation, [ 'namespace-log', 'cancel-namespace', 'delete-namespace' ], true ) ) {
			$params['namespaceId'] = [
				self::PARAM_SOURCE => 'path',
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_REQUIRED => true
			];
		}
		return $params;
	}

	/**
	 * @param array $data
	 * @param int $status
	 * @return Response
	 */
	protected function jsonResponse( array $data, int $status = 200 ): Response {
		$response = $this->getResponseFactory()->createJson( $data );
		$response->setStatus( $status );
		$response->setHeader( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
