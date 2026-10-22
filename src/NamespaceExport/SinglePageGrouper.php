<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

class SinglePageGrouper implements IDocumentGrouper {

	/** @inheritDoc */
	public function group( array $pages ): array {
		$documents = [];
		$filenames = [];
		foreach ( $pages as $page ) {
			$pageId = $page['pageId'];
			unset( $page['pageId'] );
			$stem = DocumentFilename::sanitizeTitle( $page['label'] );
			$filename = $stem . '.pdf';
			$counter = 1;
			while ( isset( $filenames[DocumentFilename::comparisonKey( $filename )] ) ) {
				$suffix = '-' . $pageId . ( $counter > 1 ? '-' . $counter : '' );
				$filename = $stem . $suffix . '.pdf';
				$counter++;
			}
			$filenames[DocumentFilename::comparisonKey( $filename )] = true;
			$documents[] = [
				'title' => $page['label'],
				'filename' => $filename,
				'pages' => [ $page ]
			];
		}
		return $documents;
	}
}
