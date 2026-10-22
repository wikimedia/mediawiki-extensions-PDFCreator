<?php

namespace MediaWiki\Extension\PDFCreator\MediaWiki\Special;

use MediaWiki\Config\Config;
use MediaWiki\Html\Html;
use OOJSPlus\Special\OOJSGridSpecialPage;

class NamespaceExportAdministration extends OOJSGridSpecialPage {

	public function __construct( private readonly Config $config ) {
		parent::__construct( 'NamespaceExportAdmin' );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'pdfcreator-export-namespaces';
	}

	public function isListed(): bool {
		return (bool)$this->config->get( 'PDFCreatorEnableNamespaceExport' ) && parent::isListed();
	}

	/** @inheritDoc */
	public function doExecute( $subPage ) {
		if ( !$this->config->get( 'PDFCreatorEnableNamespaceExport' ) ) {
			$this->getOutput()->setStatusCode( 404 );
			$this->getOutput()->showErrorPage( 'nosuchspecialpage', 'nospecialpagetext' );
			return;
		}
		$this->getOutput()->addModules( [ 'ext.pdfcreator.namespace-export-admin' ] );
		$this->getOutput()->addHTML( Html::element( 'div', [ 'class' => 'pdfcreator-namespace-exports' ] ) );
	}
}
