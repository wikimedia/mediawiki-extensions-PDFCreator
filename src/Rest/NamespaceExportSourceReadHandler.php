<?php

namespace MediaWiki\Extension\PDFCreator\Rest;

use MediaWiki\Extension\PDFCreator\INamespaceExportService;
use MediaWiki\Extension\PDFCreator\NamespaceExport\NamespaceExportSources;
use MediaWiki\Rest\Response;

class NamespaceExportSourceReadHandler extends NamespaceExportHandler {

	public function __construct(
		INamespaceExportService $exportService,
		private readonly NamespaceExportSources $sources
	) {
		parent::__construct( $exportService, 'sources' );
	}

	/** @inheritDoc */
	public function needsWriteAccess() {
		return false;
	}

	/** @inheritDoc */
	public function execute(): Response {
		$this->checkPermission();
		return $this->jsonResponse( [ 'sources' => $this->sources->getSources( $this->getAuthority()->getUser() ) ] );
	}
}
