<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

interface IDocumentGrouper {

	/**
	 * @param array $pages Collected pages from one namespace
	 * @return array Document plans containing title, filename and pages
	 */
	public function group( array $pages ): array;
}
