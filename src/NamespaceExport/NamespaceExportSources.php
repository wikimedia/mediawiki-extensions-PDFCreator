<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use MediaWiki\Config\Config;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;

class NamespaceExportSources {

	/**
	 * @param Config $config
	 * @param INamespaceExportSourceProvider[] $providers
	 */
	public function __construct(
		private readonly Config $config,
		private readonly array $providers
	) {
	}

	/**
	 * @param UserIdentity $user
	 * @return array<int,array{wikiId:string,label:string,url:string,restUrl:string,apiUrl:string}>
	 */
	public function getSources( UserIdentity $user ): array {
		$server = rtrim( $this->config->get( 'Server' ), '/' );
		$sources = [ [
			'wikiId' => WikiMap::getCurrentWikiId(),
			'label' => (string)$this->config->get( 'Sitename' ),
			'url' => $server . $this->config->get( 'ScriptPath' ),
			'restUrl' => $server . wfScript( 'rest' ),
			'apiUrl' => $server . wfScript( 'api' )
		] ];
		$seen = [ $sources[0]['wikiId'] => true ];
		foreach ( $this->providers as $provider ) {
			foreach ( $provider->getSources( $user ) as $source ) {
				if ( !isset( $source['wikiId'] )
					|| !isset( $source['label'] )
					|| !isset( $source['url'] )
					|| !isset( $source['restUrl'] )
					|| !isset( $source['apiUrl'] )
					|| !is_string( $source['wikiId'] )
					|| $source['wikiId'] === ''
					|| isset( $seen[$source['wikiId']] )
				) {
					continue;
				}
				$seen[$source['wikiId']] = true;
				$sources[] = $source;
			}
		}
		return $sources;
	}
}
