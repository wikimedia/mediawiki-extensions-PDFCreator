<?php

namespace MediaWiki\Extension\PDFCreator\Tests\Integration;

use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\PDFCreator\NamespaceExport\ExportStore;
use MediaWiki\Extension\PDFCreator\NamespaceExport\PageCollector;
use MediaWiki\Extension\PDFCreator\NamespaceExport\SinglePageGrouper;
use MediaWiki\Extension\PDFCreator\NamespaceExportService;
use MediaWiki\Language\Language;
use MediaWikiIntegrationTestCase;
use MWStake\MediaWiki\Component\ProcessManager\ManagedProcess;
use MWStake\MediaWiki\Component\ProcessManager\ProcessManager;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Integration tests for NamespaceExportService
 * These tests require full MediaWiki bootstrap to access message services
 *
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExportService
 * @group Database
 */
class NamespaceExportServiceTest extends MediaWikiIntegrationTestCase {

	private string $root;
	private ExportStore $store;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/pdfcreator-export-integration-test-' . bin2hex( random_bytes( 8 ) );
		$this->store = new ExportStore( $this->root );
	}

	protected function tearDown(): void {
		$this->removeDirectory( $this->root );
		parent::tearDown();
	}

	public function testStartCollectsBeforeEnqueueingAndBuildsSteps() {
		$this->requireZip();
		$collector = $this->createMock( PageCollector::class );
		$collector->expects( $this->once() )->method( 'collect' )->with( [ 0, 3000 ] )
			->willReturn( [ 0 => [ $this->page() ], 3000 => [] ] );
		$manager = $this->createMock( ProcessManager::class );
		$startedProcesses = 0;
		$manager->expects( $this->exactly( 2 ) )->method( 'startProcess' )
			->willReturnCallback( function ( ManagedProcess $process ) use ( &$startedProcesses ) {
				$namespace = [ 0, 3000 ][$startedProcesses];
				$this->assertSame( [ "render-$namespace-0", "archive-$namespace", "finalize-$namespace" ],
					array_keys( $process->getSteps() ) );
				$finalizeStep = $process->getSteps()["finalize-$namespace"]['args'];
				$this->assertSame( 'finalize-namespace', $finalizeStep[1] );
				$this->assertSame( $namespace, $finalizeStep[2] );
				$this->assertTrue( $finalizeStep[4] );
				$step = $process->getSteps()["render-$namespace-0"];
				$this->assertSame( 'MediaWiki\\Extension\\PDFCreator\\Process\\NamespaceExportStep', $step['class'] );
				$this->assertSame( [ 'PDFCreator.NamespaceExportProcessor' ], $step['services'] );
				$this->assertTrue( $step['args'][4] );
				$this->assertTrue( $process->getSteps()["archive-$namespace"]['args'][4] );
				$this->assertCount( 1, $this->store->getPlan( $step['args'][0] )['namespaces'][$namespace] );
				$this->assertSame( 0, $process->getTimeout() );
				$runnerProcess = new SymfonyProcess( [ PHP_BINARY, '-v' ] );
				$runnerProcess->setTimeout( (float)$process->getTimeout() );
				$this->assertNull( $runnerProcess->getTimeout() );
				return 'process-' . ++$startedProcesses;
			} );
		$service = $this->service( $manager, $collector );
		$record = $service->start( [ 0, 3000 ], $this->getTestUser()->getUser() );
		$this->assertSame( [ 0 => 'process-1', 3000 => 'process-2' ], $record['processIds'] );
		$this->assertSame( 2, $record['totalDocuments'] );
		$plan = $this->store->getPlan( $record['exportId'] );
		$this->assertSame( 'NamespacePDF', $plan['template'] );
		$this->assertSame( 'single-page', $plan['grouper'] );
		$this->assertSame( 'raw', $plan['namespaces'][3000][0]['pages'][0]['type'] );
		$this->assertSame( 0, $plan['retries'] );
		$archiveTimestamp = gmdate( 'Y-m-d_H-i-s', strtotime( $record['createdAt'] ) );
		$this->assertSame( [
			0 => 'Main_wiki_Main_' . $archiveTimestamp . '.zip',
			3000 => 'Main_wiki_Docs_' . $archiveTimestamp . '.zip'
		], $plan['archiveFilenames'] );
	}

	private function service(
		?ProcessManager $manager = null,
		?PageCollector $collector = null
	): NamespaceExportService {
		$language = $this->createMock( Language::class );
		$language->method( 'getNsText' )->willReturnMap( [ [ 0, '' ], [ 1552, 'Dev' ], [ 3000, 'Docs' ] ] );
		return new NamespaceExportService( $this->store, $collector ?? $this->createMock( PageCollector::class ),
			new SinglePageGrouper(), $manager ?? $this->createMock( ProcessManager::class ),
			new HashConfig( [ 'PDFCreatorEnableNamespaceExport' => true, 'Sitename' => 'Main wiki',
				'PDFCreatorDefaultTemplate' => 'StandardPDF',
				'PDFCreatorNamespaceExportTemplate' => 'NamespacePDF',
				'PDFCreatorNamespaceExportGrouper' => 'single-page',
				'PDFCreatorNamespaceExportRetries' => 0 ] ),
			$language );
	}

	private function page(): array {
		return [
			'pageId' => 12,
			'type' => 'page',
			'target' => 'Example',
			'label' => 'Example'
		];
	}

	private function requireZip(): void {
		if ( !class_exists( 'ZipArchive' ) ) {
			$this->markTestSkipped( 'PHP zip extension is required.' );
		}
	}

	private function removeDirectory( string $path ): void {
		if ( !is_dir( $path ) ) {
			return;
		}
		$iterator = new \RecursiveDirectoryIterator( $path, \RecursiveDirectoryIterator::SKIP_DOTS );
		$recursiveIterator = new \RecursiveIteratorIterator( $iterator, \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $recursiveIterator as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getRealPath() );
			} else {
				unlink( $file->getRealPath() );
			}
		}
		rmdir( $path );
	}
}
