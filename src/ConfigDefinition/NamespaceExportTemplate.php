<?php

namespace MediaWiki\Extension\PDFCreator\ConfigDefinition;

use BlueSpice\ConfigDefinition\IOverwriteGlobal;
use BlueSpice\ConfigDefinition\StringSetting;

class NamespaceExportTemplate extends StringSetting implements IOverwriteGlobal {

	/**
	 * @return array
	 */
	public function getPaths() {
		$feature = static::FEATURE_EXPORT;
		$ext = 'PDFCreator';
		$package = static::PACKAGE_PRO;
		return [
			static::MAIN_PATH_FEATURE . "/$feature/$ext",
			static::MAIN_PATH_EXTENSION . "/$ext/$feature",
			static::MAIN_PATH_PACKAGE . "/$package/$ext",
		];
	}

	/**
	 * @return string
	 */
	public function getGlobalName() {
		return "wgPDFCreatorNamespaceExportTemplate";
	}

	/**
	 * @return string
	 */
	public function getLabelMessageKey() {
		return 'pdfcreator-config-namespace-export-template';
	}

	/**
	 * @return string
	 */
	public function getHelpMessageKey() {
		return 'pdfcreator-config-namespace-export-template-help';
	}

}
