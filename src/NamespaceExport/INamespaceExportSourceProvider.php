<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use MediaWiki\User\UserIdentity;

interface INamespaceExportSourceProvider {

	/**
	 * @param UserIdentity $user
	 * @return array<int,array{wikiId:string,label:string,url:string,restUrl:string,apiUrl:string}>
	 */
	public function getSources( UserIdentity $user ): array;
}
