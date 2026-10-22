<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use MediaWiki\User\UserIdentity;

interface IPagePreparer {

	/**
	 * @param array $page Page specification immediately before rendering
	 * @param UserIdentity $user Initiating user
	 * @return array{page:array,events:array} Prepared specification and diagnostic log entries
	 */
	public function prepare( array $page, UserIdentity $user ): array;
}
