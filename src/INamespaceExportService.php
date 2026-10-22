<?php

namespace MediaWiki\Extension\PDFCreator;

use MediaWiki\User\UserIdentity;

interface INamespaceExportService {

	public function isEnabled(): bool;

	/**
	 * @param int[] $namespaces Validated content namespace IDs
	 * @param UserIdentity $user Initiating user
	 * @return array Export metadata, including exportId
	 */
	public function start( array $namespaces, UserIdentity $user ): array;

	/** @return array Export metadata for all administrators */
	public function listExports(): array;

	/**
	 * @param string $exportId
	 * @return array Export metadata
	 */
	public function getExport( string $exportId ): array;

	/**
	 * @param string $exportId
	 * @param string $fileId
	 * @return array{path:string,filename:string} Published archive only
	 */
	public function getArchive( string $exportId, string $fileId ): array;

	/**
	 * @param string $exportId
	 * @return array{path:string,filename:string} Log, including for failed or cancelled exports
	 */
	public function getLog( string $exportId ): array;

	/**
	 * @param string $exportId
	 * @param int $namespaceId
	 * @return array{path:string,filename:string} Namespace-specific view of the export log
	 */
	public function getNamespaceLog( string $exportId, int $namespaceId ): array;

	/**
	 * @param string $exportId
	 * @return array Export metadata after requesting cancellation
	 */
	public function cancel( string $exportId ): array;

	/**
	 * @param string $exportId
	 * @param int $namespaceId
	 * @return array Export metadata after requesting namespace cancellation
	 */
	public function cancelNamespace( string $exportId, int $namespaceId ): array;

	/**
	 * @param string $exportId Finished export to delete, including its artifacts
	 * @return void
	 */
	public function delete( string $exportId ): void;

	/**
	 * @param string $exportId
	 * @param int $namespaceId
	 * @return void
	 */
	public function deleteNamespace( string $exportId, int $namespaceId ): void;
}
