<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

interface INamespaceExportStorageDirectoryResolver {

	public function resolveDirectory( ?string $configuredDirectory ): ?string;
}
