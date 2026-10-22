<?php

namespace MediaWiki\Extension\PDFCreator;

use MediaWiki\Config\Config;
use MediaWiki\Extension\PDFCreator\NamespaceExport\DocumentFilename;
use MediaWiki\Extension\PDFCreator\NamespaceExport\ExportStore;
use MediaWiki\Extension\PDFCreator\NamespaceExport\IDocumentGrouper;
use MediaWiki\Extension\PDFCreator\NamespaceExport\PageCollector;
use MediaWiki\Extension\PDFCreator\Process\NamespaceExportStep;
use MediaWiki\Language\Language;
use MediaWiki\Rest\HttpException;
use MediaWiki\User\UserIdentity;
use MWStake\MediaWiki\Component\ProcessManager\ManagedProcess;
use MWStake\MediaWiki\Component\ProcessManager\ProcessManager;
use Throwable;

class NamespaceExportService implements INamespaceExportService {

	public const TERMINAL_STATES = [ 'completed', 'partially-completed', 'failed', 'cancelled' ];
	public const CHUNK_SIZE = ExportStore::PLAN_CHUNK_SIZE;
	private const TERMINAL_NAMESPACE_STATES = [ 'completed', 'failed', 'cancelled', 'deleted' ];

	public function __construct(
		private readonly ExportStore $store,
		private readonly PageCollector $collector,
		private readonly IDocumentGrouper $grouper,
		private readonly ProcessManager $processManager,
		private readonly Config $config,
		private readonly Language $contentLanguage
	) {
	}

	public function isEnabled(): bool {
		return (bool)$this->config->get( 'PDFCreatorEnableNamespaceExport' );
	}

	/** @inheritDoc */
	public function start( array $namespaces, UserIdentity $user ): array {
		if ( !$this->isEnabled() ) {
			throw new HttpException( 'Namespace exports are disabled.', 404 );
		}
		if ( !class_exists( \ZipArchive::class ) ) {
			throw new HttpException( 'The PHP zip extension is required for namespace exports.', 503 );
		}
		$pages = $this->collector->collect( $namespaces );
		$exportId = bin2hex( random_bytes( 16 ) );
		$createdTimestamp = time();
		$archiveTimestamp = gmdate( 'Y-m-d_H-i-s', $createdTimestamp );
		$record = [
			'exportId' => $exportId,
			'userId' => $user->getId(),
			'userName' => $user->getName(),
			'createdAt' => gmdate( 'c', $createdTimestamp ),
			'updatedAt' => gmdate( 'c', $createdTimestamp ),
			'state' => 'queued',
			'cancelRequested' => false,
			'processIds' => [],
			'completedDocuments' => 0,
			'totalDocuments' => 0,
			'namespaces' => [],
			'files' => [],
			'errors' => []
		];
		$plan = [
			'module' => 'batch',
			'grouper' => $this->config->get( 'PDFCreatorNamespaceExportGrouper' ),
			'template' => $this->config->get( 'PDFCreatorNamespaceExportTemplate' ),
			'retries' => max( 0, (int)$this->config->get( 'PDFCreatorNamespaceExportRetries' ) ),
			'archiveFilenames' => [],
			'namespaces' => []
		];
		$namespaceSteps = [];
		$archiveFilenames = [];
		foreach ( $pages as $namespace => $namespacePages ) {
			$namespaceName = $this->contentLanguage->getNsText( $namespace ) ?: 'Main';
			$archivePrefix = DocumentFilename::sanitizeTitle( (string)$this->config->get( 'Sitename' ) ) . '_' .
				DocumentFilename::sanitizeTitle( $namespaceName );
			$timestampSuffix = '_' . $archiveTimestamp;
			$maxPrefixBytes = DocumentFilename::MAX_FILENAME_BYTES - strlen( $timestampSuffix ) - strlen( '.zip' );
			$archivePrefix = rtrim( mb_strcut( $archivePrefix, 0, $maxPrefixBytes, 'UTF-8' ), ' ._' );
			$archiveStem = $archivePrefix . $timestampSuffix;
			$archiveFilename = $archiveStem . '.zip';
			$counter = 1;
			while ( isset( $archiveFilenames[DocumentFilename::comparisonKey( $archiveFilename )] ) ) {
				$archiveFilename = $archiveStem . '-' . $namespace . ( $counter > 1 ? '-' . $counter : '' ) . '.zip';
				$counter++;
			}
			$archiveFilenames[DocumentFilename::comparisonKey( $archiveFilename )] = true;
			$plan['archiveFilenames'][$namespace] = $archiveFilename;
			$documents = $this->grouper->group( $namespacePages );
			$empty = !$namespacePages;
			if ( $empty ) {
				$documents = [ [
					'title' => wfMessage( 'pdfcreator-namespace-export-empty-title' )->text(),
					'filename' => 'empty-namespace.pdf',
					'pages' => [ [
						'type' => 'raw',
						'label' => wfMessage( 'pdfcreator-namespace-export-empty-title' )->text(),
						'params' => [ 'content' => '<p>' .
							wfMessage( 'pdfcreator-namespace-export-empty-content' )->escaped() . '</p>' ]
					] ]
				] ];
			}
			$filenames = [];
			foreach ( $documents as $document ) {
				if ( !DocumentFilename::isValid( $document['filename'] ) || !$document['pages'] ) {
					throw new \RuntimeException( 'Grouping strategy returned an invalid document plan.' );
				}
				$key = DocumentFilename::comparisonKey( $document['filename'] );
				if ( isset( $filenames[$key] ) ) {
					throw new \RuntimeException( 'Grouping strategy returned duplicate document filenames.' );
				}
				$filenames[$key] = true;
			}
			if ( !$documents ) {
				throw new \RuntimeException( 'Grouping strategy returned no documents for a nonempty namespace.' );
			}
			$plan['namespaces'][$namespace] = $documents;
			$record['namespaces'][$namespace] = [
				'namespaceId' => $namespace,
				'namespaceName' => $namespaceName,
				'state' => 'queued',
				'cancelRequested' => false,
				'empty' => $empty,
				'totalDocuments' => count( $documents ),
				'completedDocuments' => 0,
				'errors' => []
			];
			$record['totalDocuments'] += count( $documents );
			$steps = [];
			for ( $offset = 0; $offset < count( $documents ); $offset += self::CHUNK_SIZE ) {
				$steps[ "render-$namespace-$offset" ] = $this->step(
					$exportId, 'render', $namespace, $offset, true
				);
			}
			$steps[ "archive-$namespace" ] = $this->step( $exportId, 'archive', $namespace, 0, true );
			$steps[ 'finalize-' . $namespace ] = $this->step(
				$exportId, 'finalize-namespace', $namespace, 0, true
			);
			$namespaceSteps[$namespace] = $steps;
		}
		$this->store->create( $record, $plan );
		$startedProcesses = 0;
		foreach ( $namespaceSteps as $namespace => $steps ) {
			try {
				$processId = $this->processManager->startProcess( new ManagedProcess( $steps, 0 ) );
				if ( !$processId ) {
					throw new \RuntimeException( 'ProcessManager did not return a process ID.' );
				}
				$startedProcesses++;
				$this->store->update( $exportId, static function ( array $record ) use ( $namespace, $processId ) {
					$record['processIds'][$namespace] = $processId;
					return $record;
				} );
			} catch ( Throwable ) {
				$this->store->update( $exportId, function ( array $record ) use ( $exportId, $namespace ) {
					$error = [ 'stage' => 'queue', 'message' => 'Could not enqueue namespace export.' ];
					$record['namespaces'][$namespace]['state'] = 'failed';
					$record['namespaces'][$namespace]['errors'][] = $error;
					$record['errors'][] = $error + [ 'namespaceId' => $namespace ];
					$this->finishExportIfReady( $exportId, $record );
					return $record;
				} );
				$this->store->log( $exportId, [ 'event' => 'namespace-queue-failed',
					'namespaceId' => $namespace, 'stage' => 'queue' ] );
			}
		}
		if ( $startedProcesses === 0 ) {
			$this->store->update( $exportId, static function ( array $record ) {
				$record['state'] = 'failed';
				$record['finishedAt'] = gmdate( 'c' );
				return $record;
			} );
			throw new HttpException( 'Could not enqueue namespace export. See the export log.', 503,
				[ 'exportId' => $exportId ] );
		}
		return $this->store->get( $exportId );
	}

	/** @inheritDoc */
	public function listExports(): array {
		return array_map(
			fn ( array $record ) => $this->getExport( $record['exportId'] ),
			$this->store->listExports()
		);
	}

	/** @inheritDoc */
	public function getExport( string $exportId ): array {
		$record = $this->store->get( $exportId );
		if ( in_array( $record['state'], self::TERMINAL_STATES, true ) ) {
			return $record;
		}
		if ( !empty( $record['processIds'] ) ) {
			$terminatedNamespaces = [];
			foreach ( $record['processIds'] as $namespace => $processId ) {
				if ( in_array( $record['namespaces'][$namespace]['state'] ?? '',
					self::TERMINAL_NAMESPACE_STATES, true )
				) {
					continue;
				}
				$info = $this->processManager->getProcessInfo( $processId );
				if ( $info && $info->getState() === 'terminated' ) {
					$terminatedNamespaces[] = (int)$namespace;
				}
			}
			if ( !$terminatedNamespaces ) {
				return $record;
			}
			return $this->store->update(
				$exportId,
				function ( array $record ) use ( $exportId, $terminatedNamespaces ) {
					foreach ( $terminatedNamespaces as $namespace ) {
						if ( in_array( $record['namespaces'][$namespace]['state'] ?? '',
							self::TERMINAL_NAMESPACE_STATES, true )
						) {
							continue;
						}
						$this->store->discardNamespaceArtifacts( $exportId, $namespace );
						$cancelled = $record['cancelRequested'] ||
							!empty( $record['namespaces'][$namespace]['cancelRequested'] );
						$record['namespaces'][$namespace]['state'] = $cancelled ? 'cancelled' : 'failed';
						if ( !$cancelled ) {
							$error = [
								'stage' => 'process',
								'message' => 'Worker ended before namespace finalization.'
							];
							$record['namespaces'][$namespace]['errors'][] = $error;
							$record['errors'][] = $error + [ 'namespaceId' => $namespace ];
						}
						$this->store->log( $exportId, [ 'event' => 'namespace-worker-terminated',
							'namespaceId' => $namespace, 'state' => $record['namespaces'][$namespace]['state'] ] );
					}
					$this->finishExportIfReady( $exportId, $record );
					return $record;
				}
			);
		}
		if ( empty( $record['processId'] ) ) {
			return $record;
		}
		$info = $this->processManager->getProcessInfo( $record['processId'] );
		if ( $info && $info->getState() === 'terminated' ) {
			$record = $this->store->update( $exportId, function ( array $record ) use ( $exportId ) {
				if ( !in_array( $record['state'], self::TERMINAL_STATES, true ) ) {
					$this->store->discardArtifacts( $exportId );
					$record['state'] = $record['cancelRequested'] ? 'cancelled' : 'failed';
					$record['finishedAt'] = gmdate( 'c' );
					$record['currentNamespace'] = null;
					$record['files'] = [];
					$hasUncancelledNamespace = false;
					foreach ( $record['namespaces'] as &$namespaceRecord ) {
						$namespaceRecord['state'] = $record['cancelRequested'] ? 'cancelled'
							: ( !empty( $namespaceRecord['cancelRequested'] ) ? 'cancelled' : 'failed' );
						$hasUncancelledNamespace = $hasUncancelledNamespace ||
							$namespaceRecord['state'] === 'failed';
					}
					unset( $namespaceRecord );
					if ( !$record['cancelRequested'] && !$hasUncancelledNamespace ) {
						$record['state'] = 'cancelled';
					}
					$record['errors'][] = [ 'stage' => 'process', 'message' => 'Worker ended before finalization.' ];
					$this->store->log( $exportId, [ 'event' => 'worker-terminated', 'state' => $record['state'] ] );
				}
				return $record;
			} );
		}
		return $record;
	}

	public static function aggregateState( array $namespaces ): ?string {
		$activeNamespaces = array_filter( $namespaces, static fn ( array $namespace ) =>
			$namespace['state'] !== 'deleted'
		);
		foreach ( $activeNamespaces as $namespace ) {
			if ( !in_array( $namespace['state'], self::TERMINAL_NAMESPACE_STATES, true ) ) {
				return null;
			}
		}
		$completed = count( array_filter( $activeNamespaces, static fn ( array $namespace ) =>
			$namespace['state'] === 'completed'
		) );
		$cancelled = count( array_filter( $activeNamespaces, static fn ( array $namespace ) =>
			$namespace['state'] === 'cancelled'
		) );
		return $completed === count( $activeNamespaces ) ? 'completed'
			: ( $completed > 0 ? 'partially-completed'
				: ( $cancelled === count( $activeNamespaces ) ? 'cancelled' : 'failed' ) );
	}

	/** @inheritDoc */
	public function getArchive( string $exportId, string $fileId ): array {
		$record = $this->getExport( $exportId );
		foreach ( $record['files'] as $file ) {
			if ( $file['fileId'] === $fileId ) {
				if ( ( $record['namespaces'][$file['namespaceId']]['state'] ?? null ) !== 'completed' ) {
					throw new HttpException( 'Export archive is not available in this state.', 409 );
				}
				return [
					'path' => $this->store->directory( $exportId ) . '/' . $file['filename'],
					'filename' => $file['filename']
				];
			}
		}
		throw new HttpException( 'Export archive does not exist.', 404 );
	}

	/** @inheritDoc */
	public function getLog( string $exportId ): array {
		return [ 'path' => $this->store->directory( $exportId ) . '/export.log',
			'filename' => 'namespace-export-' . $exportId . '.log' ];
	}

	/** @inheritDoc */
	public function getNamespaceLog( string $exportId, int $namespaceId ): array {
		$record = $this->getExport( $exportId );
		if ( !isset( $record['namespaces'][$namespaceId] )
			|| $record['namespaces'][$namespaceId]['state'] === 'deleted'
		) {
			throw new HttpException( 'Namespace export does not exist.', 404 );
		}
		return [
			'path' => $this->store->directory( $exportId ) . '/export.log',
			'filename' => 'namespace-export-' . $exportId . '-namespace-' . $namespaceId . '.log'
		];
	}

	/** @inheritDoc */
	public function cancel( string $exportId ): array {
		return $this->store->update( $exportId, static function ( array $record ) {
			if ( in_array( $record['state'], self::TERMINAL_STATES, true ) ) {
				throw new HttpException( 'Finished exports cannot be cancelled.', 409 );
			}
			$record['cancelRequested'] = true;
			$record['state'] = 'cancelling';
			return $record;
		} );
	}

	/** @inheritDoc */
	public function cancelNamespace( string $exportId, int $namespaceId ): array {
		$record = $this->store->update( $exportId, static function ( array $record ) use ( $namespaceId ) {
			if ( !isset( $record['namespaces'][$namespaceId] ) ||
				in_array(
					$record['namespaces'][$namespaceId]['state'],
					[ 'deleted', 'completed', 'failed', 'cancelled' ],
					true
				)
			) {
				throw new HttpException( 'Namespace export cannot be cancelled.', 409 );
			}
			if ( in_array( $record['state'], self::TERMINAL_STATES, true ) || $record['cancelRequested'] ) {
				throw new HttpException( 'Export is already finished or cancelling.', 409 );
			}
			$record['namespaces'][$namespaceId]['cancelRequested'] = true;
			$record['namespaces'][$namespaceId]['state'] = 'cancelling';
			return $record;
		} );
		$this->store->log( $exportId, [ 'event' => 'namespace-cancel-requested', 'namespaceId' => $namespaceId ] );
		return $record;
	}

	/** @inheritDoc */
	public function delete( string $exportId ): void {
		$this->getExport( $exportId );
		$this->store->update( $exportId, static function ( array $record ) {
			if ( !in_array( $record['state'], self::TERMINAL_STATES, true ) ) {
				throw new HttpException( 'Only finished exports can be deleted.', 409 );
			}
			$record['state'] = 'deleting';
			return $record;
		} );
		$this->store->delete( $exportId );
	}

	/** @inheritDoc */
	public function deleteNamespace( string $exportId, int $namespaceId ): void {
		$this->getExport( $exportId );
		$deleteExport = false;
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $namespaceId, &$deleteExport ) {
			if ( !isset( $record['namespaces'][$namespaceId] ) ||
				$record['namespaces'][$namespaceId]['state'] === 'deleted'
			) {
				throw new HttpException( 'Namespace export does not exist.', 404 );
			}
			$namespaceState = $record['namespaces'][$namespaceId]['state'] ?? null;
			$legacyTerminalState = $namespaceState === null &&
				in_array( $record['state'], self::TERMINAL_STATES, true );
			if ( !$legacyTerminalState &&
				!in_array( $namespaceState, [ 'completed', 'failed', 'cancelled' ], true )
			) {
				throw new HttpException( 'Namespace export is not finished.', 409 );
			}
			foreach ( $record['files'] as $file ) {
				if ( (int)$file['namespaceId'] === $namespaceId ) {
					$this->store->deleteArchive( $exportId, $file['filename'] );
				}
			}
			$record['files'] = array_values( array_filter( $record['files'], static fn ( array $file ) =>
				(int)$file['namespaceId'] !== $namespaceId
			) );
			$record['namespaces'][$namespaceId]['state'] = 'deleted';
			$record['namespaces'][$namespaceId]['errors'] = [];
			$deleteExport = count( array_filter( $record['namespaces'], static fn ( array $namespace ) =>
				$namespace['state'] !== 'deleted'
			) ) === 0;
			return $record;
		} );
		if ( $deleteExport ) {
			$this->store->delete( $exportId );
		}
	}

	private function step(
		string $exportId, string $operation, int $namespace = 0, int $offset = 0, bool $namespaceScoped = false
	): array {
		return [
			'class' => NamespaceExportStep::class,
			'services' => [ 'PDFCreator.NamespaceExportProcessor' ],
			'args' => [ $exportId, $operation, $namespace, $offset, $namespaceScoped ]
		];
	}

	private function finishExportIfReady( string $exportId, array &$record ): void {
		if ( in_array( $record['state'], self::TERMINAL_STATES, true ) ) {
			return;
		}
		$state = self::aggregateState( $record['namespaces'] );
		if ( $state === null ) {
			return;
		}
		$record['state'] = $state;
		$record['finishedAt'] = gmdate( 'c' );
		$record['currentNamespace'] = null;
		try {
			$this->store->cleanWork( $exportId );
		} catch ( Throwable $exception ) {
			$record['errors'][] = [ 'stage' => 'cleanup', 'message' => $exception->getMessage() ];
		}
		$this->store->log( $exportId, [ 'event' => $state ] );
	}
}
