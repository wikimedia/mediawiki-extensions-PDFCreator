<?php

namespace MediaWiki\Extension\PDFCreator\Tests\Unit;

use DirectoryIterator;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\PDFCreator\NamespaceExport\ExportStore;
use MediaWiki\Extension\PDFCreator\NamespaceExport\INamespaceExportSourceProvider;
use MediaWiki\Extension\PDFCreator\NamespaceExport\IPagePreparer;
use MediaWiki\Extension\PDFCreator\NamespaceExport\NamespaceExportSources;
use MediaWiki\Extension\PDFCreator\NamespaceExport\PageCollector;
use MediaWiki\Extension\PDFCreator\NamespaceExport\Processor;
use MediaWiki\Extension\PDFCreator\NamespaceExport\SinglePageGrouper;
use MediaWiki\Extension\PDFCreator\NamespaceExportService;
use MediaWiki\Extension\PDFCreator\PDFCreator;
use MediaWiki\Extension\PDFCreator\Process\NamespaceExportStep;
use MediaWiki\Extension\PDFCreator\Utility\ExportResult;
use MediaWiki\Extension\PDFCreator\Utility\ExportSpecification;
use MediaWiki\Extension\PDFCreator\Utility\ExportStatus;
use MediaWiki\Extension\PDFCreator\Utility\TargetResult;
use MediaWiki\Language\Language;
use MediaWiki\Page\RedirectLookup;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Rest\HttpException;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use MWStake\MediaWiki\Component\ProcessManager\ProcessInfo;
use MWStake\MediaWiki\Component\ProcessManager\ProcessManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Wikimedia\Rdbms\FakeResultWrapper;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;
use ZipArchive;

/**
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\PageCollector
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\SinglePageGrouper
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\DocumentFilename
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\ExportStore
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\NamespaceExportSources
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExport\Processor
 * @covers \MediaWiki\Extension\PDFCreator\NamespaceExportService
 * @covers \MediaWiki\Extension\PDFCreator\Process\NamespaceExportStep
 */
class NamespaceExportTest extends TestCase {

	private string $root;
	private ExportStore $store;
	private string $exportId;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/pdfcreator-export-test-' . bin2hex( random_bytes( 8 ) );
		$this->store = new ExportStore( $this->root );
		$this->exportId = str_repeat( 'a', 32 );
	}

	protected function tearDown(): void {
		$this->removeDirectory( $this->root );
		parent::tearDown();
	}

	public function testSourceProvidersExtendCurrentWikiWithoutReplacingIt(): void {
		$user = $this->createMock( UserIdentity::class );
		$currentWikiId = WikiMap::getCurrentWikiId();
		$provider = $this->createMock( INamespaceExportSourceProvider::class );
		$provider->expects( $this->once() )->method( 'getSources' )->with( $user )->willReturn( [
			[
				'wikiId' => $currentWikiId,
				'label' => 'Replacement',
				'url' => 'https://wiki.example/replacement',
				'restUrl' => 'https://wiki.example/replacement/rest.php',
				'apiUrl' => 'https://wiki.example/replacement/api.php'
			],
			[
				'wikiId' => 'child-wiki',
				'label' => 'Child wiki',
				'url' => 'https://wiki.example/child',
				'restUrl' => 'https://wiki.example/child/rest.php',
				'apiUrl' => 'https://wiki.example/child/api.php'
			]
		] );
		$sources = new NamespaceExportSources( new HashConfig( [
			'Server' => 'https://wiki.example',
			'ScriptPath' => '/w',
			'Sitename' => 'Main wiki'
		] ), [ $provider ] );

		$result = $sources->getSources( $user );

		$this->assertCount( 2, $result );
		$this->assertSame( $currentWikiId, $result[0]['wikiId'] );
		$this->assertSame( 'Main wiki', $result[0]['label'] );
		$this->assertSame( 'child-wiki', $result[1]['wikiId'] );
	}

	/** @dataProvider provideCollectedPageNamespaces */
	public function testCollectionPreservesEmptyNamespacesAndDoesNotPinRevisions(
		int $namespace, string $prefixedTitle
	) {
		$query = $this->createMock( SelectQueryBuilder::class );
		$query->method( 'select' )->willReturnSelf();
		$query->method( 'from' )->willReturnSelf();
		$query->expects( $this->once() )->method( 'where' )
			->with( [ 'page_namespace' => [ $namespace, 3000 ] ] )->willReturnSelf();
		$query->expects( $this->once() )->method( 'orderBy' )
			->with( [ 'page_namespace', 'page_title' ] )->willReturnSelf();
		$query->method( 'caller' )->willReturnSelf();
		$query->method( 'fetchResultSet' )->willReturn( new FakeResultWrapper( [
			(object)[ 'page_id' => 12, 'page_namespace' => $namespace, 'page_title' => 'Example' ]
		] ) );
		$database = $this->createMock( IReadableDatabase::class );
		$database->method( 'newSelectQueryBuilder' )->willReturn( $query );
		$provider = $this->createMock( IConnectionProvider::class );
		$provider->method( 'getReplicaDatabase' )->willReturn( $database );
		$namespaceInfo = $this->createMock( NamespaceInfo::class );
		$namespaceInfo->method( 'getContentNamespaces' )->willReturn( [ $namespace, 3000 ] );
		$title = $this->mockTitle( $prefixedTitle );
		$titles = $this->createMock( TitleFactory::class );
		$titles->expects( $this->once() )->method( 'makeTitle' )->with( $namespace, 'Example' )->willReturn( $title );
		$collector = new PageCollector( $provider, $namespaceInfo, $titles );
		$this->assertSame( [
			$namespace => [ [ 'pageId' => 12, 'type' => 'page', 'target' => $prefixedTitle, 'label' => 'Example' ] ],
			3000 => []
		], $collector->collect( [ 3000, $namespace ] ) );
	}

	public static function provideCollectedPageNamespaces(): array {
		return [ 'main' => [ 0, 'Example' ], 'custom' => [ 1552, 'Dev:Example' ] ];
	}

	public function testCollectionRejectsNonContentNamespace() {
		$provider = $this->createMock( IConnectionProvider::class );
		$provider->expects( $this->never() )->method( 'getReplicaDatabase' );
		$namespaceInfo = $this->createMock( NamespaceInfo::class );
		$namespaceInfo->method( 'getContentNamespaces' )->willReturn( [ 0 ] );
		$collector = new PageCollector( $provider, $namespaceInfo, $this->createMock( TitleFactory::class ) );
		$this->expectException( \InvalidArgumentException::class );
		$collector->collect( [ 1 ] );
	}

	public function testSinglePageGrouping() {
		$this->assertSame( [ [ 'title' => 'Example', 'filename' => 'Example.pdf',
			'pages' => [ [ 'type' => 'page', 'target' => 'Example', 'label' => 'Example' ] ] ] ],
			( new SinglePageGrouper() )->group( [ $this->page() ] ) );
	}

	/** @dataProvider providePageTitleFilenames */
	public function testPageTitleFilenames( string $title, string $expected ) {
		$page = $this->page();
		$page['label'] = $title;
		$document = ( new SinglePageGrouper() )->group( [ $page ] )[0];
		$this->assertSame( $expected, $document['filename'] );
		$this->assertSame( $title, $document['title'] );
	}

	public static function providePageTitleFilenames(): array {
		return [
			'spaces and namespace' => [ 'Dev:My first page', 'Dev_My_first_page.pdf' ],
			'repeated spaces' => [ '  My   first page  ', 'My_first_page.pdf' ],
			'unicode whitespace' => [ "My\u{00A0}page", 'My_page.pdf' ],
			'unicode letters' => [ "Dev:\u{00DC}bersicht Seite", "Dev_\u{00DC}bersicht_Seite.pdf" ],
			'path separators' => [ 'Dev:Parent/Child', 'Dev_Parent_Child.pdf' ],
			'reserved device' => [ 'CON', '_CON.pdf' ]
		];
	}

	public function testWhitespaceReplacementCannotOverwriteAnotherPdf() {
		$first = $this->page();
		$first['label'] = 'Test page';
		$second = $first;
		$second['pageId'] = 13;
		$second['label'] = 'Test_page';
		$documents = ( new SinglePageGrouper() )->group( [ $first, $second ] );
		$this->assertSame( [ 'Test_page.pdf', 'Test_page-13.pdf' ], array_column( $documents, 'filename' ) );
	}

	public function testStorePersistsPlansUpdatesAndLogs() {
		$this->createExport();
		$this->store->update( $this->exportId, static function ( array $record ) {
			$record['state'] = 'running';
			return $record;
		} );
		$this->store->log( $this->exportId, [ 'event' => 'test', 'page' => 'Example' ] );
		$reopened = new ExportStore( $this->root );
		$this->assertSame( 'running', $reopened->get( $this->exportId )['state'] );
		$this->assertSame( 1, $reopened->getPlan( $this->exportId )['retries'] );
		$this->assertSame( 'batch', $reopened->getPlanMetadata( $this->exportId )['module'] );
		$this->assertFileDoesNotExist( $reopened->directory( $this->exportId ) . '/plan.json' );
		$this->assertFileExists( $reopened->directory( $this->exportId ) . '/plan-0-0.json' );
		$this->assertCount( 1, $reopened->listExports() );
		$this->assertStringContainsString( 'Example', file_get_contents(
			$reopened->directory( $this->exportId ) . '/export.log' ) );
	}

	public function testPlanChunksAndLegacyPlanMigration() {
		$documents = array_fill( 0, 11, $this->document() );
		$this->createExport( [ 0 => $documents ] );
		$directory = $this->store->directory( $this->exportId );
		$this->assertCount( 10, $this->store->getPlanChunk( $this->exportId, 0, 0 ) );
		$this->assertCount( 1, $this->store->getPlanChunk( $this->exportId, 0, 10 ) );
		$this->assertSame( $documents, $this->store->getPlan( $this->exportId )['namespaces'][0] );

		$legacyPlan = $this->store->getPlan( $this->exportId );
		unlink( $directory . '/plan-0-0.json' );
		unlink( $directory . '/plan-0-1.json' );
		unlink( $directory . '/plan-meta.json' );
		file_put_contents( $directory . '/plan.json', json_encode( $legacyPlan, JSON_THROW_ON_ERROR ) );

		$this->assertSame( 'batch', $this->store->getPlanMetadata( $this->exportId )['module'] );
		$this->assertCount( 1, $this->store->getPlanChunk( $this->exportId, 0, 10 ) );
		$this->assertFileExists( $directory . '/plan-0-0.json' );
	}

	public function testStoreRequiresPrivateConfiguration() {
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 503 );
		( new ExportStore( null ) )->checkAvailability();
	}

	public function testStoreRejectsPublicDirectory() {
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 503 );
		( new ExportStore( $this->root . '/exports', [ $this->root ] ) )->checkAvailability();
	}

	public function testStoreRejectsPathTraversal() {
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 404 );
		$this->store->get( '../record' );
	}

	public function testStartIsDisabledWhenFeatureFlagIsFalse() {
		$collector = $this->createMock( PageCollector::class );
		$collector->expects( $this->never() )->method( 'collect' );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 404 );
		$this->service( null, $collector, false )->start( [ 0 ], $this->user() );
	}

	public function testNamespaceArchiveUsesNameAndPagesUseUnprefixedLabels() {
		$this->requireZip();
		$page = $this->page();
		$page['target'] = 'Dev:Example';
		$collector = $this->createMock( PageCollector::class );
		$collector->method( 'collect' )->with( [ 1552 ] )->willReturn( [ 1552 => [ $page ] ] );
		$manager = $this->createMock( ProcessManager::class );
		$manager->method( 'startProcess' )->willReturn( 'process-1' );
		$service = $this->service( $manager, $collector );
		$record = $service->start( [ 1552 ], $this->user() );
		$exportId = $record['exportId'];
		$this->assertSame( 'Dev', $record['namespaces'][1552]['namespaceName'] );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$this->assertSame( 'Example.pdf', $spec->getParams()['filename'] );
			$this->assertSame( 'Dev:Example', $spec->getPageSpecs()[0]['target'] );
			return $this->writePdf( $spec );
		} );
		$processor = $this->processor( $renderer );
		$processor->render( $exportId, 1552, 0 );
		$processor->archive( $exportId, 1552 );
		$processor->finalize( $exportId );
		$plan = $this->store->getPlan( $exportId );
		$expectedFilename = $plan['archiveFilenames'][1552];
		$file = $service->getArchive( $exportId, 'namespace-1552' );
		$this->assertSame( $expectedFilename, $file['filename'] );
		$this->assertFileExists( $file['path'] );
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $file['path'] ) );
		$this->assertSame( 'Example.pdf', $zip->getNameIndex( 0 ) );
		$zip->close();
	}

	public function testQueueFailureIsLimitedToItsNamespace() {
		$this->requireZip();
		$collector = $this->createMock( PageCollector::class );
		$collector->method( 'collect' )->willReturn( [ 0 => [ $this->page() ], 3000 => [ $this->page() ] ] );
		$manager = $this->createMock( ProcessManager::class );
		$manager->expects( $this->exactly( 2 ) )->method( 'startProcess' )
			->willReturnCallback( static function () use ( &$calls ) {
				if ( $calls++ === 0 ) {
					throw new RuntimeException( 'Queue unavailable' );
				}
				return 'process-2';
			} );
		$calls = 0;

		$record = $this->service( $manager, $collector )->start( [ 0, 3000 ], $this->user() );
		$this->assertSame( [ 3000 => 'process-2' ], $record['processIds'] );
		$this->assertSame( 'failed', $record['namespaces'][0]['state'] );
		$this->assertSame( 'queued', $record['namespaces'][3000]['state'] );
		$this->assertSame( 'queued', $record['state'] );
		$log = file_get_contents( $this->store->directory( $record['exportId'] ) . '/export.log' );
		$this->assertStringNotContainsString( 'Queue unavailable', $log );
	}

	public function testNamespacesPublishIndependentlyAndExportWaitsForAllWorkers() {
		$this->requireZip();
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willReturnCallback( [ $this, 'writePdf' ] );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$processor->finalizeNamespace( $this->exportId, 0 );

		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'running', $record['state'] );
		$this->assertSame( 'completed', $record['namespaces'][0]['state'] );
		$this->assertSame( 'queued', $record['namespaces'][3000]['state'] );
		$this->assertFileExists( $this->service()->getArchive( $this->exportId, 'namespace-0' )['path'] );

		$processor->render( $this->exportId, 3000, 0 );
		$processor->archive( $this->exportId, 3000 );
		$processor->finalizeNamespace( $this->exportId, 3000 );
		$this->assertSame( 'completed', $this->store->get( $this->exportId )['state'] );
	}

	public function testRenderingArchivesAndPublication() {
		$this->requireZip();
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$this->assertTrue( $spec->getOptions()['no-redirect'] );
			$this->assertArrayNotHasKey( 'rev-id', $spec->getPageSpecs()[0]['params'] );
			$this->assertArrayNotHasKey( 'namespace-export', $spec->getPageSpecs()[0]['params'] );
			$this->assertTrue( $spec->getPageSpecs()[0]['params']['stable'] );
			return $this->writePdf( $spec );
		} );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$this->assertSame( 'ready', $this->store->get( $this->exportId )['namespaces'][0]['state'] );
		$this->assertSame( [], $this->store->get( $this->exportId )['files'] );
		$processor->finalize( $this->exportId );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'completed', $record['state'] );
		$this->assertSame( 1, $record['completedDocuments'] );
		$this->assertFileDoesNotExist( $this->store->directory( $this->exportId ) . '/work' );
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $this->store->directory( $this->exportId ) . '/namespace-0.zip' ) );
		$this->assertSame( "%PDF-1.4\n%%EOF\n", $zip->getFromName( 'Example.pdf' ) );
		$zip->close();
	}

	public function testCancellationDuringBackendCallDiscardsResult() {
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$result = $this->writePdf( $spec );
			$this->service()->cancel( $this->exportId );
			return $result;
		} );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$processor->finalize( $this->exportId );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'cancelled', $record['state'] );
		$this->assertSame( [], $record['files'] );
		$this->assertFileDoesNotExist( $this->store->directory( $this->exportId ) . '/work' );
		$this->assertFileDoesNotExist( $this->store->directory( $this->exportId ) . '/namespace-0.zip' );
		$this->assertFileExists( $this->service()->getLog( $this->exportId )['path'] );
	}

	public function testNamespaceCancellationDoesNotStopOtherNamespace() {
		$this->requireZip();
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willReturnCallback( function ( $spec ) {
			$result = $this->writePdf( $spec );
			if ( str_ends_with( $spec->getParams()['filesystem-path'], '/0' ) ) {
				$this->service()->cancelNamespace( $this->exportId, 0 );
			}
			return $result;
		} );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$processor->render( $this->exportId, 3000, 0 );
		$processor->archive( $this->exportId, 3000 );
		$processor->finalize( $this->exportId );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'partially-completed', $record['state'] );
		$this->assertSame( 'cancelled', $record['namespaces'][0]['state'] );
		$this->assertSame( 'completed', $record['namespaces'][3000]['state'] );
		$this->assertSame( [ 'namespace-3000' ], array_column( $record['files'], 'fileId' ) );
		$this->assertFileDoesNotExist( $this->store->directory( $this->exportId ) . '/namespace-0.zip' );
		$this->assertFileExists( $this->store->directory( $this->exportId ) . '/namespace-3000.zip' );
	}

	public function testNamespaceFailureDoesNotPreventOtherArchives() {
		$this->requireZip();
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willReturnCallback( function ( $spec ) {
			if ( str_ends_with( $spec->getParams()['filesystem-path'], '/0' ) ) {
				throw new RuntimeException( 'Broken page content' );
			}
			return $this->writePdf( $spec );
		} );
		$processor = $this->processor( $renderer );
		foreach ( [ 0, 3000 ] as $namespace ) {
			$processor->render( $this->exportId, $namespace, 0 );
			$processor->archive( $this->exportId, $namespace );
		}
		$processor->finalize( $this->exportId );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'partially-completed', $record['state'] );
		$this->assertSame( 'Example', $record['namespaces'][0]['errors'][0]['page'] );
		$this->assertSame( '/edit/Example', $record['namespaces'][0]['errors'][0]['editUrl'] );
		$this->assertSame( 3000, $record['files'][0]['namespaceId'] );
		$log = file_get_contents( $this->store->directory( $this->exportId ) . '/export.log' );
		$this->assertStringContainsString( 'Broken page content', $log );
		$this->assertStringContainsString( '"page":"Example"', $log );
		$this->assertStringContainsString( '"document":"Example"', $log );
		$this->assertStringContainsString( '"pages":["Example"]', $log );
	}

	public function testTransientFailuresRespectRetryCount() {
		$this->createExport();
		$attempt = 0;
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->exactly( 2 ) )->method( 'create' )->willReturnCallback(
			function ( $spec ) use ( &$attempt ) {
				if ( $attempt++ === 0 ) {
					throw new ConnectException(
						'Backend unavailable',
						new Request( 'POST', 'http://renderer.invalid' )
					);
				}
				return $this->writePdf( $spec );
			}
		);
		$this->processor( $renderer )->render( $this->exportId, 0, 0 );
		$this->assertSame( 1, $this->store->get( $this->exportId )['completedDocuments'] );
	}

	public function testZeroRetriesDoesNotRetryTransientFailures() {
		$this->createExport( null, 0 );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willThrowException(
			new ConnectException( 'Backend unavailable', new Request( 'POST', 'http://renderer.invalid' ) ) );
		$this->processor( $renderer )->render( $this->exportId, 0, 0 );
		$this->assertSame( 'failed', $this->store->get( $this->exportId )['namespaces'][0]['state'] );
	}

	public function testWorkerLogsMissingPageAndLeavesRenderingToProvider() {
		$this->createExport();
		$redirects = $this->createMock( RedirectLookup::class );
		$redirects->expects( $this->never() )->method( 'getRedirectTarget' );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$this->assertSame( 'page', $spec->getPageSpecs()[0]['type'] );
			$this->assertArrayNotHasKey( 'rev-id', $spec->getPageSpecs()[0]['params'] );
			return $this->writePdf( $spec );
		} );
		$this->processor( $renderer, $redirects, false )->render( $this->exportId, 0, 0 );
		$this->assertStringContainsString( 'page-missing', file_get_contents(
			$this->store->directory( $this->exportId ) . '/export.log' ) );
		$this->assertSame( 1, $this->store->get( $this->exportId )['completedDocuments'] );
	}

	public function testOptionalPreparerSelectsRevisionAndLogsAtRenderTime() {
		$this->createExport();
		$preparer = $this->createMock( IPagePreparer::class );
		$preparer->expects( $this->once() )->method( 'prepare' )->willReturnCallback( function ( $page, $user ) {
			$this->assertArrayNotHasKey( 'rev-id', $page['params'] );
			$this->assertSame( 10, $user->getId() );
			$page['params']['rev-id'] = 42;
			return [ 'page' => $page, 'events' => [ [ 'event' => 'revision-selected', 'revisionId' => 42 ] ] ];
		} );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$this->assertSame( 42, $spec->getPageSpecs()[0]['params']['rev-id'] );
			return $this->writePdf( $spec );
		} );
		$this->processor( $renderer, null, true, true, [ $preparer ] )->render( $this->exportId, 0, 0 );
		$log = file_get_contents( $this->store->directory( $this->exportId ) . '/export.log' );
		$this->assertStringContainsString( 'revision-selected', $log );
		$this->assertStringContainsString( '"page":"Example"', $log );
		$this->assertArrayNotHasKey(
			'params',
			$this->store->getPlan( $this->exportId )['namespaces'][0][0]['pages'][0]
		);
	}

	public function testOptionalPreparerCanRenderUnapprovedPageAsEmptyAndLogIt() {
		$this->createExport();
		$preparer = $this->createMock( IPagePreparer::class );
		$preparer->method( 'prepare' )->willReturnCallback( static function ( $page ) {
			$page['type'] = 'raw';
			$page['params']['content'] = '<div></div>';
			return [ 'page' => $page, 'events' => [ [ 'event' => 'no-approved-revision' ] ] ];
		} );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( function ( $spec ) {
			$this->assertSame( 'raw', $spec->getPageSpecs()[0]['type'] );
			$this->assertSame( '<div></div>', $spec->getPageSpecs()[0]['params']['content'] );
			return $this->writePdf( $spec );
		} );
		$this->processor( $renderer, null, true, true, [ $preparer ] )->render( $this->exportId, 0, 0 );
		$this->assertSame( 1, $this->store->get( $this->exportId )['completedDocuments'] );
		$this->assertStringContainsString( 'no-approved-revision', file_get_contents(
			$this->store->directory( $this->exportId ) . '/export.log' ) );
	}

	public function testPreparerFailureReportsPageAndPreparationStage() {
		$this->createExport();
		$preparer = $this->createMock( IPagePreparer::class );
		$preparer->method( 'prepare' )->willThrowException( new RuntimeException( 'Preparation failed' ) );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->never() )->method( 'create' );
		$this->processor( $renderer, null, true, true, [ $preparer ] )->render( $this->exportId, 0, 0 );
		$error = $this->store->get( $this->exportId )['namespaces'][0]['errors'][0];
		$this->assertSame( 'Example', $error['page'] );
		$this->assertSame( 'prepare', $error['stage'] );
	}

	public function testCancellationDiscardsAlreadyStagedArchive() {
		$this->requireZip();
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willReturnCallback( [ $this, 'writePdf' ] );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->archive( $this->exportId, 0 );
		$directory = $this->store->directory( $this->exportId );
		$this->assertFileExists( $directory . '/work/namespace-0.zip' );
		$this->service()->cancel( $this->exportId );
		$processor->finalize( $this->exportId );
		$this->assertSame( 'cancelled', $this->store->get( $this->exportId )['state'] );
		$this->assertFileDoesNotExist( $directory . '/work' );
		$this->assertFileDoesNotExist( $directory . '/namespace-0.zip' );
	}

	public function testTerminatedNamespaceWorkerLeavesSiblingRunning() {
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$this->store->update( $this->exportId, static function ( array $record ) {
			$record['state'] = 'running';
			return $record;
		} );
		$directory = $this->store->directory( $this->exportId );
		file_put_contents( $this->store->workDirectory( $this->exportId, 0 ) . '/partial.pdf', 'failed' );
		file_put_contents( $this->store->workDirectory( $this->exportId, 3000 ) . '/partial.pdf', 'active' );
		$terminated = $this->createMock( ProcessInfo::class );
		$terminated->method( 'getState' )->willReturn( 'terminated' );
		$running = $this->createMock( ProcessInfo::class );
		$running->method( 'getState' )->willReturn( 'running' );
		$manager = $this->createMock( ProcessManager::class );
		$manager->method( 'getProcessInfo' )->willReturnMap( [
			[ 'process-1', $terminated ], [ 'process-2', $running ]
		] );

		$record = $this->service( $manager )->getExport( $this->exportId );
		$this->assertSame( 'running', $record['state'] );
		$this->assertSame( 'failed', $record['namespaces'][0]['state'] );
		$this->assertSame( 'queued', $record['namespaces'][3000]['state'] );
		$this->assertFileDoesNotExist( $directory . '/work/0' );
		$this->assertFileExists( $directory . '/work/3000/partial.pdf' );
	}

	public function testEnqueueFailureRemainsVisibleWithFinishedStatus() {
		$this->requireZip();
		$collector = $this->createMock( PageCollector::class );
		$collector->method( 'collect' )->willReturn( [ 0 => [ $this->page() ] ] );
		$manager = $this->createMock( ProcessManager::class );
		$manager->method( 'startProcess' )->willThrowException( new RuntimeException( 'Queue unavailable' ) );
		try {
			$this->service( $manager, $collector )->start( [ 0 ], $this->user() );
			$this->fail( 'Expected enqueue failure.' );
		} catch ( HttpException $exception ) {
			$this->assertSame( 503, $exception->getCode() );
		}
		$records = $this->store->listExports();
		$this->assertCount( 1, $records );
		$this->assertSame( 'failed', $records[0]['state'] );
		$this->assertSame( 'failed', $records[0]['namespaces'][0]['state'] );
		$this->assertArrayHasKey( 'finishedAt', $records[0] );
	}

	public function testFatalWorkerFailureCleansArtifactsAndFinishesNamespaceStates() {
		$this->createExport();
		$directory = $this->store->directory( $this->exportId );
		file_put_contents( $this->store->workDirectory( $this->exportId ) . '/namespace-0.zip', 'staged' );
		file_put_contents( $directory . '/Dev.zip', 'unpublished named archive' );
		$processor = $this->processor( $this->createMock( PDFCreator::class ) );
		$processor->fail( $this->exportId, new RuntimeException( 'Worker failed' ) );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'failed', $record['state'] );
		$this->assertSame( 'failed', $record['namespaces'][0]['state'] );
		$this->assertSame( [], $record['files'] );
		$this->assertArrayHasKey( 'finishedAt', $record );
		$this->assertFileDoesNotExist( $directory . '/work' );
		$this->assertFileDoesNotExist( $directory . '/Dev.zip' );
		$this->assertFileExists( $directory . '/export.log' );
	}

	public function testActiveExportsCannotBeDeleted() {
		$this->createExport();
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 409 );
		$this->service()->delete( $this->exportId );
	}

	public function testDeletingNamespaceOnlyRemovesItsArchiveAndRecord() {
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$directory = $this->store->directory( $this->exportId );
		file_put_contents( $directory . '/Main.zip', 'main archive' );
		file_put_contents( $directory . '/Docs.zip', 'docs archive' );
		$this->store->update( $this->exportId, static function ( array $record ) {
			$record['state'] = 'completed';
			$record['namespaces'][0]['state'] = 'completed';
			$record['namespaces'][3000]['state'] = 'completed';
			$record['files'] = [
				[ 'fileId' => 'namespace-0', 'namespaceId' => 0, 'filename' => 'Main.zip' ],
				[ 'fileId' => 'namespace-3000', 'namespaceId' => 3000, 'filename' => 'Docs.zip' ]
			];
			return $record;
		} );
		$service = $this->service();
		$service->deleteNamespace( $this->exportId, 0 );
		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'deleted', $record['namespaces'][0]['state'] );
		$this->assertSame( [ 'namespace-3000' ], array_column( $record['files'], 'fileId' ) );
		$this->assertFileDoesNotExist( $directory . '/Main.zip' );
		$this->assertFileExists( $directory . '/Docs.zip' );
		$this->assertSame( 'namespace-export-' . $this->exportId . '-namespace-3000.log',
			$service->getNamespaceLog( $this->exportId, 3000 )['filename'] );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 404 );
		$service->getNamespaceLog( $this->exportId, 0 );
	}

	public function testFailedNamespaceCanBeDeletedWhileSiblingIsRunning() {
		$this->createExport( [ 0 => [ $this->document() ], 3000 => [ $this->document() ] ] );
		$directory = $this->store->directory( $this->exportId );
		file_put_contents( $directory . '/Docs.zip', 'sibling archive' );
		$this->store->update( $this->exportId, static function ( array $record ) {
			$record['state'] = 'running';
			$record['namespaces'][0]['state'] = 'failed';
			$record['namespaces'][3000]['state'] = 'running';
			$record['files'] = [ [ 'fileId' => 'namespace-3000', 'namespaceId' => 3000,
				'filename' => 'Docs.zip' ] ];
			return $record;
		} );

		$this->service()->deleteNamespace( $this->exportId, 0 );

		$record = $this->store->get( $this->exportId );
		$this->assertSame( 'running', $record['state'] );
		$this->assertSame( 'deleted', $record['namespaces'][0]['state'] );
		$this->assertSame( 'running', $record['namespaces'][3000]['state'] );
		$this->assertFileExists( $directory . '/Docs.zip' );
	}

	public function testPreparationFailureRetainsPageListAndExactPage() {
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->never() )->method( 'create' );
		$this->processor( $renderer, null, true, false )->render( $this->exportId, 0, 0 );
		$error = $this->store->get( $this->exportId )['namespaces'][0]['errors'][0];
		$this->assertSame( 'Example', $error['page'] );
		$this->assertSame( [ 'Example' ], $error['pages'] );
	}

	public function testGroupedBackendFailureDoesNotBlameLastPreparedPage() {
		$document = $this->document();
		$document['pages'][] = [ 'type' => 'page', 'target' => 'Other', 'label' => 'Other' ];
		$this->createExport( [ 0 => [ $document ] ] );
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willThrowException( new RuntimeException( 'Backend render failed' ) );
		$this->processor( $renderer )->render( $this->exportId, 0, 0 );
		$error = $this->store->get( $this->exportId )['namespaces'][0]['errors'][0];
		$this->assertNull( $error['page'] );
		$this->assertSame( [ 'Example', 'Other' ], $error['pages'] );
	}

	/** @dataProvider provideInvalidPdfOutputs */
	public function testInvalidPdfOutputReportsMissingOrEmptyFile( bool $missing, string $message ) {
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->method( 'create' )->willReturnCallback( function ( $spec ) use ( $missing ) {
			$result = $this->writePdf( $spec );
			$params = $spec->getParams();
			$path = $params['filesystem-path'] . '/' . $params['filename'];
			if ( $missing ) {
				unlink( $path );
			} else {
				file_put_contents( $path, '' );
			}
			return $result;
		} );
		$this->processor( $renderer )->render( $this->exportId, 0, 0 );
		$error = $this->store->get( $this->exportId )['namespaces'][0]['errors'][0];
		$this->assertSame( 'Example', $error['page'] );
		$this->assertSame( $message, $error['message'] );
	}

	public static function provideInvalidPdfOutputs(): array {
		return [
			'missing' => [ true, 'Expected PDF output file was not created: Example.pdf' ],
			'empty' => [ false, 'PDF output file is empty: Example.pdf' ]
		];
	}

	public function testCompletedDocumentsAreNotRenderedAgain() {
		$this->createExport();
		$renderer = $this->createMock( PDFCreator::class );
		$renderer->expects( $this->once() )->method( 'create' )->willReturnCallback( [ $this, 'writePdf' ] );
		$processor = $this->processor( $renderer );
		$processor->render( $this->exportId, 0, 0 );
		$processor->render( $this->exportId, 0, 0 );
	}

	public function testProcessStepDelegatesWithoutBrowserProceed() {
		$processor = $this->createMock( Processor::class );
		$processor->expects( $this->once() )->method( 'render' )->with( $this->exportId, 3000, 10 );
		$step = new NamespaceExportStep( $processor, $this->exportId, 'render', 3000, 10 );
		$this->assertSame( [ 'exportId' => $this->exportId ], $step->execute() );
	}

	public function writePdf( ExportSpecification $spec ): ExportResult {
		$params = $spec->getParams();
		$path = $params['filesystem-path'] . '/' . $params['filename'];
		file_put_contents( $path, "%PDF-1.4\n%%EOF\n" );
		$status = new ExportStatus( true );
		return new ExportResult( $status, new TargetResult( $status, 'filesystem', $params['filename'],
			[ 'data' => $path ] ) );
	}

	private function createExport( ?array $namespaces = null, int $retries = 1 ): void {
		$namespaces ??= [ 0 => [ $this->document() ] ];
		$record = [ 'exportId' => $this->exportId, 'userId' => 10, 'userName' => 'Admin',
			'createdAt' => gmdate( 'c' ), 'updatedAt' => gmdate( 'c' ), 'state' => 'queued',
			'processIds' => [], 'cancelRequested' => false, 'completedDocuments' => 0,
			'totalDocuments' => 0, 'files' => [], 'errors' => [], 'namespaces' => [] ];
		foreach ( $namespaces as $namespace => $documents ) {
			$record['processIds'][$namespace] = 'process-' . ( count( $record['processIds'] ) + 1 );
			$record['namespaces'][$namespace] = [ 'state' => 'queued', 'cancelRequested' => false, 'empty' => false,
				'namespaceId' => $namespace, 'completedDocuments' => 0,
				'totalDocuments' => count( $documents ), 'errors' => [] ];
			$record['totalDocuments'] += count( $documents );
		}
		$this->store->create( $record, [ 'module' => 'batch', 'template' => 'StandardPDF',
			'retries' => $retries, 'namespaces' => $namespaces ] );
	}

	private function page(): array {
		return [ 'pageId' => 12, 'type' => 'page', 'target' => 'Example', 'label' => 'Example' ];
	}

	private function document(): array {
		return ( new SinglePageGrouper() )->group( [ $this->page() ] )[0];
	}

	private function user(): User {
		$user = $this->createMock( User::class );
		$user->method( 'getId' )->willReturn( 10 );
		$user->method( 'getName' )->willReturn( 'Admin' );
		return $user;
	}

	private function mockTitle( string $text, bool $exists = true ): Title&MockObject {
		$title = $this->createMock( Title::class );
		$title->method( 'getPrefixedDBkey' )->willReturn( $text );
		$title->method( 'getPrefixedText' )->willReturn( $text );
		$title->method( 'getText' )->willReturn( str_contains( $text, ':' ) ? explode( ':', $text, 2 )[1] : $text );
		$title->method( 'getFullText' )->willReturn( $text );
		$title->method( 'exists' )->willReturn( $exists );
		$title->method( 'getLocalURL' )->willReturn( '/edit/' . $text );
		return $title;
	}

	private function service(
		?ProcessManager $manager = null, ?PageCollector $collector = null, bool $enabled = true
	): NamespaceExportService {
		$language = $this->createMock( Language::class );
		$language->method( 'getNsText' )->willReturnMap( [ [ 0, '' ], [ 1552, 'Dev' ], [ 3000, 'Docs' ] ] );
		return new NamespaceExportService( $this->store, $collector ?? $this->createMock( PageCollector::class ),
			new SinglePageGrouper(), $manager ?? $this->createMock( ProcessManager::class ),
			new HashConfig( [ 'PDFCreatorEnableNamespaceExport' => $enabled, 'Sitename' => 'Main wiki',
				'PDFCreatorDefaultTemplate' => 'StandardPDF',
				'PDFCreatorNamespaceExportTemplate' => 'NamespacePDF',
				'PDFCreatorNamespaceExportGrouper' => 'single-page',
				'PDFCreatorNamespaceExportRetries' => 0 ] ),
			$language );
	}

	private function processor(
		PDFCreator $renderer, ?RedirectLookup $redirects = null, bool $pageExists = true, bool $allowRead = true,
		array $preparers = []
	): Processor {
		$titles = $this->createMock( TitleFactory::class );
		$titles->method( 'newFromText' )->willReturnCallback( fn ( $text ) => $this->mockTitle( $text ) );
		$titles->method( 'newFromDBkey' )->willReturnCallback( fn ( $text ) => $this->mockTitle( $text, $pageExists ) );
		$titles->method( 'newFromLinkTarget' )->willReturnCallback( static fn ( $target ) => $target );
		$users = $this->createMock( UserFactory::class );
		$users->method( 'newFromId' )->willReturn( $this->user() );
		$permissions = $this->createMock( PermissionManager::class );
		$permissions->method( 'userCan' )->willReturn( $allowRead );
		return new Processor( $this->store, $renderer, $titles, $users, $permissions,
			$redirects ?? $this->createMock( RedirectLookup::class ), $preparers );
	}

	private function requireZip(): void {
		if ( !class_exists( ZipArchive::class ) ) {
			$this->markTestSkipped( 'PHP zip extension is required.' );
		}
	}

	private function removeDirectory( string $path ): void {
		if ( is_link( $path ) ) {
			unlink( $path );
			return;
		}
		if ( !is_dir( $path ) ) {
			return;
		}
		foreach ( new DirectoryIterator( $path ) as $entry ) {
			if ( $entry->isDot() ) {
				continue;
			}
			if ( $entry->isDir() && !$entry->isLink() ) {
				$this->removeDirectory( $entry->getPathname() );
			} else {
				unlink( $entry->getPathname() );
			}
		}
		rmdir( $path );
	}
}
