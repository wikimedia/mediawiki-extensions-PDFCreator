<?php

namespace MediaWiki\Extension\PDFCreator\Process;

use LogicException;
use MediaWiki\Extension\PDFCreator\NamespaceExport\Processor as NamespaceExportProcessor;
use MWStake\MediaWiki\Component\ProcessManager\IProcessStep;
use Throwable;

class NamespaceExportStep implements IProcessStep {

	public function __construct(
		private readonly NamespaceExportProcessor $processor,
		private readonly string $exportId,
		private readonly string $operation,
		private readonly int $namespace = 0,
		private readonly int $offset = 0,
		private readonly bool $namespaceScoped = false
	) {
	}

	/** @inheritDoc */
	public function execute( $data = [] ): array {
		try {
			switch ( $this->operation ) {
				case 'render':
					$this->processor->render( $this->exportId, $this->namespace, $this->offset );
					break;
				case 'archive':
					$this->processor->archive( $this->exportId, $this->namespace );
					break;
				case 'finalize':
					$this->processor->finalize( $this->exportId );
					break;
				case 'finalize-namespace':
					$this->processor->finalizeNamespace( $this->exportId, $this->namespace );
					break;
				default:
					throw new LogicException( 'Unknown namespace export process operation.' );
			}
		} catch ( Throwable $exception ) {
			if ( $this->namespaceScoped ) {
				$this->processor->failNamespaceWorker( $this->exportId, $this->namespace, $exception );
			} else {
				$this->processor->fail( $this->exportId, $exception );
			}
			throw $exception;
		}
		return [ 'exportId' => $this->exportId ];
	}
}
