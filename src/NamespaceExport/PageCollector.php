<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use InvalidArgumentException;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\TitleFactory;
use Wikimedia\Rdbms\IConnectionProvider;

class PageCollector {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly NamespaceInfo $namespaceInfo,
		private readonly TitleFactory $titleFactory
	) {
	}

	/**
	 * @param int[] $namespaces
	 * @return array<int,array> Namespace IDs mapped to page specifications without revision IDs
	 */
	public function collect( array $namespaces ): array {
		if ( !$namespaces || !array_is_list( $namespaces ) ) {
			throw new InvalidArgumentException( 'Select at least one content namespace.' );
		}
		$contentNamespaces = $this->namespaceInfo->getContentNamespaces();
		$pages = [];
		foreach ( $namespaces as $namespace ) {
			if ( !is_int( $namespace ) || !in_array( $namespace, $contentNamespaces, true ) ) {
				throw new InvalidArgumentException( 'Only content namespace IDs are accepted.' );
			}
			$pages[$namespace] = [];
		}
		ksort( $pages, SORT_NUMERIC );
		$result = $this->connectionProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->where( [ 'page_namespace' => array_keys( $pages ) ] )
			->orderBy( [ 'page_namespace', 'page_title' ] )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $result as $row ) {
			$title = $this->titleFactory->makeTitle( (int)$row->page_namespace, $row->page_title );
			$pages[(int)$row->page_namespace][] = [
				'pageId' => (int)$row->page_id,
				'type' => 'page',
				'target' => $title->getPrefixedDBkey(),
				'label' => $title->getText()
			];
		}
		return $pages;
	}
}
