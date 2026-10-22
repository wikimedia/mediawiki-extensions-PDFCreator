<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use MediaWiki\Extension\PDFCreator\NamespaceExportService;
use MediaWiki\Extension\PDFCreator\PDFCreator;
use MediaWiki\Extension\PDFCreator\Utility\ExportContext;
use MediaWiki\Extension\PDFCreator\Utility\ExportSpecification;
use MediaWiki\Html\Html;
use MediaWiki\Page\RedirectLookup;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use RuntimeException;
use Throwable;
use ZipArchive;

class Processor {

	/**
	 * @param ExportStore $store
	 * @param PDFCreator $pdfCreator
	 * @param TitleFactory $titleFactory
	 * @param UserFactory $userFactory
	 * @param PermissionManager $permissionManager
	 * @param RedirectLookup $redirectLookup
	 * @param IPagePreparer[] $pagePreparers
	 */
	public function __construct(
		private readonly ExportStore $store,
		private readonly PDFCreator $pdfCreator,
		private readonly TitleFactory $titleFactory,
		private readonly UserFactory $userFactory,
		private readonly PermissionManager $permissionManager,
		private readonly RedirectLookup $redirectLookup,
		private readonly array $pagePreparers = []
	) {
	}

	public function render( string $exportId, int $namespace, int $offset ): void {
		$record = $this->store->get( $exportId );
		if ( $this->shouldSkip( $record, $namespace ) ) {
			$this->finishNamespaceCancellation( $exportId, $namespace );
			return;
		}
		$plan = $this->store->getPlanMetadata( $exportId );
		$user = $this->userFactory->newFromId( $record['userId'] );
		$documents = $this->store->getPlanChunk( $exportId, $namespace, $offset );
		foreach ( $documents as $index => $document ) {
			$record = $this->store->get( $exportId );
			if ( $this->shouldSkip( $record, $namespace ) ) {
				$this->finishNamespaceCancellation( $exportId, $namespace );
				return;
			}
			if ( $offset + $index < $record['namespaces'][$namespace]['completedDocuments'] ) {
				continue;
			}
			$this->store->update( $exportId, static function ( array $record ) use ( $namespace ) {
				if ( !$record['cancelRequested'] &&
					empty( $record['namespaces'][$namespace]['cancelRequested'] )
				) {
					$record['state'] = 'running';
					$record['currentNamespace'] = $namespace;
					$record['namespaces'][$namespace]['state'] = 'running';
				}
				return $record;
			} );
			$currentPage = null;
			$stage = 'prepare';
			try {
				foreach ( $document['pages'] as $pageIndex => $page ) {
					$page['params']['stable'] = true;
					if ( $page['type'] === 'page' ) {
						$currentPage = $page['target'];
						$title = $this->titleFactory->newFromDBkey( $page['target'] );
						if ( !$title || !$this->permissionManager->userCan( 'read', $user, $title ) ) {
							throw new RuntimeException( 'No permission to read page: ' . $page['target'] );
						}
						if ( !$title->exists() ) {
							$this->store->log( $exportId, [ 'event' => 'page-missing', 'namespaceId' => $namespace,
								'page' => $title->getPrefixedText() ] );
						} else {
							$redirect = $this->redirectLookup->getRedirectTarget( $title );
							if ( $redirect ) {
								$targetTitle = $this->titleFactory->newFromLinkTarget( $redirect )->getFullText();
								$page['type'] = 'raw';
								$page['params']['content'] = Html::element( 'p', [],
									wfMessage( 'pdfcreator-namespace-export-redirect', $targetTitle )->text() );
								$this->store->log( $exportId, [ 'event' => 'redirect', 'namespaceId' => $namespace,
									'page' => $title->getPrefixedText(), 'target' => $targetTitle ] );
							}
						}
						foreach ( $this->pagePreparers as $preparer ) {
							$prepared = $preparer->prepare( $page, $user );
							$page = $prepared['page'];
							foreach ( $prepared['events'] as $event ) {
								$this->store->log( $exportId, $event + [ 'namespaceId' => $namespace,
									'page' => $title->getPrefixedText() ] );
							}
						}
					}
					$document['pages'][$pageIndex] = $page;
				}
				$currentPage = null;
				$stage = 'render';
				$relevantTitle = $this->titleFactory->newFromText(
					$document['pages'][0]['target'] ?? 'Namespace export', $namespace
				);
				$context = new ExportContext( $user, $relevantTitle );
				$directory = $this->store->workDirectory( $exportId, $namespace );
				$spec = new ExportSpecification( $plan['module'], 'wiki', 'filesystem', '', $document['pages'], [
					'title' => $document['title'],
					'template' => $plan['template'],
					'filename' => $document['filename'],
					'filesystem-path' => $directory
				], [ 'no-redirect' => true ] );
				$attempt = 0;
				while ( true ) {
					$latestRecord = $this->store->get( $exportId );
					if ( $latestRecord['cancelRequested'] ||
						!empty( $latestRecord['namespaces'][$namespace]['cancelRequested'] )
					) {
						$this->finishNamespaceCancellation( $exportId, $namespace );
						return;
					}
					try {
						$result = $this->pdfCreator->create( $spec, $context );
						if ( !$result->getStatus()->isGood() ) {
							throw new RuntimeException( $result->getStatus()->getText() );
						}
						$target = $result->getResult();
						if ( !$target || !$target->getStatus()->isGood() ) {
							throw new RuntimeException(
								$target ? $target->getStatus()->getText() : 'No PDF result.'
							);
						}
						$path = $directory . '/' . $document['filename'];
						clearstatcache( true, $path );
						if ( !is_file( $path ) ) {
							throw new RuntimeException(
								'Expected PDF output file was not created: ' . $document['filename']
							);
						}
						if ( filesize( $path ) === 0 ) {
							throw new RuntimeException(
								'PDF output file is empty: ' . $document['filename']
							);
						}
						break;
					} catch ( Throwable $exception ) {
						if ( $attempt >= $plan['retries'] || !$this->isTransient( $exception ) ) {
							throw $exception;
						}
						$attempt++;
						$this->store->log( $exportId, [ 'event' => 'retry', 'namespaceId' => $namespace,
							'document' => $document['title'], 'attempt' => $attempt ] );
					}
				}
				if ( $this->shouldSkip( $this->store->get( $exportId ), $namespace ) ) {
					if ( !$this->finishNamespaceCancellation( $exportId, $namespace ) && is_file( $path ) ) {
						unlink( $path );
					}
					return;
				}
				$this->store->log( $exportId, [ 'event' => 'document-completed', 'namespaceId' => $namespace,
					'document' => $document['title'], 'filename' => $document['filename'] ] );
				$this->store->update( $exportId, static function ( array $record ) use ( $namespace ) {
					$record['completedDocuments']++;
					$record['namespaces'][$namespace]['completedDocuments']++;
					return $record;
				} );
			} catch ( Throwable $exception ) {
				if ( $this->finishNamespaceCancellation( $exportId, $namespace ) ) {
					return;
				}
				$page = $currentPage;
				if ( $page === null && count( $document['pages'] ) === 1 ) {
					$page = $document['pages'][0]['target'] ?? null;
				}
				$title = $page ? $this->titleFactory->newFromText( $page ) : null;
				$error = [ 'stage' => $stage, 'page' => $page, 'document' => $document['title'],
					'pages' => array_column( $document['pages'], 'target' ),
					'editUrl' => $title?->getLocalURL( [ 'action' => 'edit' ] ),
					'message' => $exception->getMessage() ];
				$this->failNamespace( $exportId, $namespace, $error );
				return;
			}
		}
	}

	public function archive( string $exportId, int $namespace ): void {
		$record = $this->store->get( $exportId );
		if ( $this->shouldSkip( $record, $namespace ) ) {
			$this->finishNamespaceCancellation( $exportId, $namespace );
			return;
		}
		$zip = new ZipArchive();
		try {
			$path = $this->store->workDirectory( $exportId ) . '/namespace-' . $namespace . '.zip';
			if ( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
				throw new RuntimeException( 'Cannot create namespace ZIP archive.' );
			}
			try {
				$namespaceDirectory = $this->store->workDirectory( $exportId, $namespace );
				for ( $offset = 0; $offset < $record['namespaces'][$namespace]['totalDocuments'];
					$offset += NamespaceExportService::CHUNK_SIZE
				) {
					$documents = $this->store->getPlanChunk( $exportId, $namespace, $offset );
					foreach ( $documents as $document ) {
						$pdf = $namespaceDirectory . '/' . $document['filename'];
						if ( !is_file( $pdf ) || !$zip->addFile( $pdf, $document['filename'] ) ) {
							throw new RuntimeException( 'Cannot add PDF to archive: ' . $document['title'] );
						}
					}
				}
			} catch ( Throwable $exception ) {
				$zip->close();
				throw $exception;
			}
			if ( !$zip->close() ) {
				throw new RuntimeException( 'Cannot finalize namespace ZIP archive.' );
			}
			$cancelled = false;
			$this->store->update( $exportId, static function ( array $record ) use ( $namespace, &$cancelled ) {
				if ( !empty( $record['namespaces'][$namespace]['cancelRequested'] ) ) {
					$record['namespaces'][$namespace]['state'] = 'cancelled';
					$cancelled = true;
				} else {
					$record['namespaces'][$namespace]['state'] = 'ready';
				}
				return $record;
			} );
			if ( $cancelled ) {
				$this->store->discardNamespaceArtifacts( $exportId, $namespace );
				$this->store->log( $exportId, [ 'event' => 'namespace-cancelled', 'namespaceId' => $namespace ] );
				return;
			}
			$this->store->cleanNamespaceWork( $exportId, $namespace );
			$this->finishNamespaceCancellation( $exportId, $namespace );
		} catch ( Throwable $exception ) {
			$this->failNamespace( $exportId, $namespace,
				[ 'stage' => 'archive', 'message' => $exception->getMessage() ] );
		}
	}

	public function finalize( string $exportId ): void {
		$plan = $this->store->getPlanMetadata( $exportId );
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $plan ) {
			if ( in_array( $record['state'], NamespaceExportService::TERMINAL_STATES, true ) ) {
				return $record;
			}
			if ( $record['cancelRequested'] ) {
				$this->store->discardArtifacts( $exportId );
				$record['state'] = 'cancelled';
				foreach ( $record['namespaces'] as &$namespaceRecord ) {
					$namespaceRecord['state'] = 'cancelled';
				}
				unset( $namespaceRecord );
			} else {
				foreach ( $record['namespaces'] as $namespace => &$namespaceRecord ) {
					if ( !empty( $namespaceRecord['cancelRequested'] ) ) {
						$this->store->discardNamespaceArtifacts( $exportId, (int)$namespace );
						$namespaceRecord['state'] = 'cancelled';
						continue;
					}
					if ( $namespaceRecord['state'] !== 'ready' ) {
						continue;
					}
					$stagedFilename = 'namespace-' . $namespace . '.zip';
					$filename = $plan['archiveFilenames'][$namespace] ?? $stagedFilename;
					if ( !rename( $this->store->workDirectory( $exportId ) . '/' . $stagedFilename,
						$this->store->directory( $exportId ) . '/' . $filename )
					) {
						throw new RuntimeException( 'Cannot publish namespace archive.' );
					}
					$namespaceRecord['state'] = 'completed';
					if ( $namespaceRecord['empty'] ) {
						$namespaceRecord['message'] = wfMessage(
							'pdfcreator-namespace-export-empty-completed'
						)->text();
					}
					$record['files'][] = [ 'fileId' => 'namespace-' . $namespace,
						'namespaceId' => $namespace, 'filename' => $filename ];
				}
				unset( $namespaceRecord );
				$activeNamespaces = array_filter( $record['namespaces'], static fn ( array $namespaceRecord ) =>
					$namespaceRecord['state'] !== 'deleted'
				);
				$completedNamespaces = count( array_filter( $activeNamespaces, static fn ( array $namespaceRecord ) =>
					$namespaceRecord['state'] === 'completed'
				) );
				$cancelledNamespaces = count( array_filter( $activeNamespaces, static fn ( array $namespaceRecord ) =>
					$namespaceRecord['state'] === 'cancelled'
				) );
				$record['state'] = $completedNamespaces === count( $activeNamespaces ) ? 'completed'
					: ( $completedNamespaces > 0 ? 'partially-completed'
						: ( $cancelledNamespaces === count( $activeNamespaces ) ? 'cancelled' : 'failed' ) );
			}
			$this->store->cleanWork( $exportId );
			$record['finishedAt'] = gmdate( 'c' );
			$record['currentNamespace'] = null;
			$this->store->log( $exportId, [ 'event' => $record['state'] ] );
			return $record;
		} );
	}

	public function finalizeNamespace( string $exportId, int $namespace ): void {
		$plan = $this->store->getPlanMetadata( $exportId );
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $namespace, $plan ) {
			if ( in_array( $record['state'], NamespaceExportService::TERMINAL_STATES, true ) ) {
				return $record;
			}
			if ( $record['cancelRequested'] || !empty( $record['namespaces'][$namespace]['cancelRequested'] ) ) {
				$this->store->discardNamespaceArtifacts( $exportId, $namespace );
				$record['namespaces'][$namespace]['state'] = 'cancelled';
			} elseif ( $record['namespaces'][$namespace]['state'] === 'ready' ) {
				$stagedFilename = 'namespace-' . $namespace . '.zip';
				$filename = $plan['archiveFilenames'][$namespace] ?? $stagedFilename;
				if ( !rename( $this->store->workDirectory( $exportId ) . '/' . $stagedFilename,
					$this->store->directory( $exportId ) . '/' . $filename )
				) {
					throw new RuntimeException( 'Cannot publish namespace archive.' );
				}
				$record['namespaces'][$namespace]['state'] = 'completed';
				if ( $record['namespaces'][$namespace]['empty'] ) {
					$record['namespaces'][$namespace]['message'] =
						wfMessage( 'pdfcreator-namespace-export-empty-completed' )->text();
				}
				$record['files'][] = [ 'fileId' => 'namespace-' . $namespace,
					'namespaceId' => $namespace, 'filename' => $filename ];
			}
			$this->finishExportIfReady( $exportId, $record );
			return $record;
		} );
	}

	public function fail( string $exportId, Throwable $exception ): void {
		$this->store->log( $exportId, [ 'event' => 'worker-failed' ] );
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $exception ) {
			$this->store->discardArtifacts( $exportId );
			$record['files'] = [];
			$record['state'] = $record['cancelRequested'] ? 'cancelled' : 'failed';
			$record['finishedAt'] = gmdate( 'c' );
			$record['currentNamespace'] = null;
			foreach ( $record['namespaces'] as &$namespaceRecord ) {
				$namespaceRecord['state'] = $record['cancelRequested'] || !empty( $namespaceRecord['cancelRequested'] )
					? 'cancelled' : 'failed';
			}
			unset( $namespaceRecord );
			$record['errors'][] = [ 'stage' => 'worker', 'message' => $exception->getMessage() ];
			return $record;
		} );
	}

	private function shouldSkip( array $record, int $namespace ): bool {
		return $record['cancelRequested'] || in_array( $record['state'], NamespaceExportService::TERMINAL_STATES, true )
			|| !empty( $record['namespaces'][$namespace]['cancelRequested'] )
			|| in_array( $record['namespaces'][$namespace]['state'],
				[ 'failed', 'ready', 'completed', 'cancelled', 'deleted', 'cancelling' ], true );
	}

	private function finishNamespaceCancellation( string $exportId, int $namespace ): bool {
		$record = $this->store->get( $exportId );
		if ( !$record['cancelRequested'] && empty( $record['namespaces'][$namespace]['cancelRequested'] ) ) {
			return false;
		}
		$changed = false;
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $namespace, &$changed ) {
			if ( ( $record['cancelRequested'] || !empty( $record['namespaces'][$namespace]['cancelRequested'] ) ) &&
				$record['namespaces'][$namespace]['state'] !== 'cancelled'
			) {
				$this->store->discardNamespaceArtifacts( $exportId, $namespace );
				$record['namespaces'][$namespace]['state'] = 'cancelled';
				$changed = true;
			}
			$this->finishExportIfReady( $exportId, $record );
			return $record;
		} );
		if ( $changed ) {
			$this->store->log( $exportId, [ 'event' => 'namespace-cancelled', 'namespaceId' => $namespace ] );
		}
		return true;
	}

	private function failNamespace( string $exportId, int $namespace, array $error ): void {
		$logEntry = [ 'event' => 'namespace-failed', 'namespaceId' => $namespace,
			'stage' => $error['stage'] ];
		foreach ( [ 'page', 'document', 'pages', 'message' ] as $key ) {
			if ( array_key_exists( $key, $error ) ) {
				$logEntry[$key] = $error[$key];
			}
		}
		$this->store->log( $exportId, $logEntry );
		$this->store->update( $exportId, function ( array $record ) use ( $exportId, $namespace, $error ) {
			$cancelled = $record['cancelRequested'] || !empty( $record['namespaces'][$namespace]['cancelRequested'] );
			$this->store->discardNamespaceArtifacts( $exportId, $namespace );
			$record['namespaces'][$namespace]['state'] = $cancelled ? 'cancelled' : 'failed';
			if ( !$cancelled ) {
				$record['namespaces'][$namespace]['errors'][] = $error;
			}
			$this->finishExportIfReady( $exportId, $record );
			return $record;
		} );
	}

	public function failNamespaceWorker( string $exportId, int $namespace, Throwable $exception ): void {
		$this->failNamespace( $exportId, $namespace,
			[ 'stage' => 'worker', 'message' => $exception->getMessage() ] );
	}

	private function finishExportIfReady( string $exportId, array &$record ): void {
		if ( in_array( $record['state'], NamespaceExportService::TERMINAL_STATES, true ) ) {
			return;
		}
		$state = NamespaceExportService::aggregateState( $record['namespaces'] );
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

	private function isTransient( Throwable $exception ): bool {
		do {
			if ( $exception instanceof ConnectException ) {
				return true;
			}
			if ( $exception instanceof RequestException && $exception->hasResponse() ) {
				$status = $exception->getResponse()->getStatusCode();
				return $status === 429 || $status >= 500;
			}
			$exception = $exception->getPrevious();
		} while ( $exception );
		return false;
	}
}
