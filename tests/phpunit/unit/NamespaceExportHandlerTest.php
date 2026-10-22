<?php

namespace MediaWiki\Extension\PDFCreator\Tests\Unit;

use MediaWiki\Extension\PDFCreator\INamespaceExportService;
use MediaWiki\Extension\PDFCreator\NamespaceExport\NamespaceExportSources;
use MediaWiki\Extension\PDFCreator\Rest\NamespaceExportHandler;
use MediaWiki\Extension\PDFCreator\Rest\NamespaceExportReadHandler;
use MediaWiki\Extension\PDFCreator\Rest\NamespaceExportSourceReadHandler;
use MediaWiki\Extension\PDFCreator\Rest\NamespaceExportWriteHandler;
use MediaWiki\Permissions\Authority;
use MediaWiki\Rest\HttpException;
use MediaWiki\Rest\RequestData;
use MediaWiki\Rest\ResponseFactory;
use MediaWiki\Rest\Validator\Validator;
use MediaWiki\Session\Session;
use MediaWiki\Session\SessionProvider;
use MediaWiki\Session\Token;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\User\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\PDFCreator\Rest\NamespaceExportHandler
 * @covers \MediaWiki\Extension\PDFCreator\Rest\NamespaceExportReadHandler
 * @covers \MediaWiki\Extension\PDFCreator\Rest\NamespaceExportSourceReadHandler
 * @covers \MediaWiki\Extension\PDFCreator\Rest\NamespaceExportWriteHandler
 */
class NamespaceExportHandlerTest extends TestCase {

	public function testSourceDiscoveryHasNoPathParameters(): void {
		$handler = new NamespaceExportSourceReadHandler(
			$this->createMock( INamespaceExportService::class ),
			$this->createMock( NamespaceExportSources::class )
		);

		$this->assertSame( [], $handler->getParamSettings() );
	}

	public function testSourceDiscoveryRequiresExportPermission(): void {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->never() )->method( 'isEnabled' );
		$sources = $this->createMock( NamespaceExportSources::class );
		$sources->expects( $this->never() )->method( 'getSources' );
		$handler = $this->getMockBuilder( NamespaceExportSourceReadHandler::class )
			->setConstructorArgs( [ $service, $sources ] )
			->onlyMethods( [ 'getAuthority', 'getValidatedParams', 'getResponseFactory' ] )->getMock();
		$this->configureHandler( $handler, false );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 403 );

		$handler->execute();
	}

	public function testSourceDiscoveryReturnsRegisteredSources(): void {
		$service = $this->createMock( INamespaceExportService::class );
		$service->method( 'isEnabled' )->willReturn( true );
		$sourceList = [ [ 'wikiId' => 'child-wiki', 'label' => 'Child wiki' ] ];
		$sources = $this->createMock( NamespaceExportSources::class );
		$sources->expects( $this->once() )->method( 'getSources' )
			->with( $this->isInstanceOf( User::class ) )->willReturn( $sourceList );
		$handler = $this->getMockBuilder( NamespaceExportSourceReadHandler::class )
			->setConstructorArgs( [ $service, $sources ] )
			->onlyMethods( [ 'getAuthority', 'getValidatedParams', 'getResponseFactory' ] )->getMock();
		$this->configureHandler( $handler, true );

		$response = $handler->execute();

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( [ 'sources' => $sourceList ], json_decode( (string)$response->getBody(), true ) );
	}

	/** @dataProvider provideReadOperations */
	public function testReads( string $operation, string $method, array $arguments, array $result, array $expected ) {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( $method )->with( ...$arguments )->willReturn( $result );
		$handler = $this->newReadHandler( $service, $operation );
		$response = $handler->execute();
		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame( $expected, json_decode( (string)$response->getBody(), true ) );
		$this->assertSame( 'private, no-store', $response->getHeaderLine( 'Cache-Control' ) );
		$this->assertFalse( $handler->needsWriteAccess() );
	}

	public static function provideReadOperations(): array {
		return [
			'list all exports' => [ 'list', 'listExports', [], [ [ 'exportId' => 'export-1' ] ],
				[ 'exports' => [ [ 'exportId' => 'export-1' ] ] ] ],
			'status' => [ 'status', 'getExport', [ 'export-1' ], [ 'state' => 'running' ],
				[ 'state' => 'running' ] ]
		];
	}

	/** @dataProvider provideOperations */
	public function testPermissionRequired( string $operation, bool $write ) {
		$service = $this->createMock( INamespaceExportService::class );
		foreach ( [ 'start', 'listExports', 'getExport', 'getArchive', 'getLog', 'getNamespaceLog', 'cancel',
			'cancelNamespace', 'delete', 'deleteNamespace' ] as $method
		) {
			$service->expects( $this->never() )->method( $method );
		}
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 403 );
		if ( $write ) {
			$this->newWriteHandler( $service, $operation, [], false )->execute();
		} else {
			$this->newReadHandler( $service, $operation, false )->execute();
		}
	}

	public static function provideOperations(): array {
		return [
			[ 'list', false ], [ 'status', false ], [ 'archive', false ], [ 'log', false ], [ 'namespace-log', false ],
			[ 'start', true ], [ 'cancel', true ], [ 'delete', true ],
			[ 'cancel-namespace', true ], [ 'delete-namespace', true ]
		];
	}

	public function testPermissionCheckedBeforeValidation() {
		$handler = $this->newReadHandler( $this->createMock( INamespaceExportService::class ), 'list', false );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 403 );
		$handler->validate( $this->createMock( Validator::class ) );
	}

	public function testStartNormalizesNamespaces() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( 'start' )
			->with( [ 0, 3000 ], $this->isInstanceOf( User::class ) )
			->willReturn( [ 'exportId' => 'export-1', 'state' => 'queued' ] );
		$handler = $this->newWriteHandler( $service, 'start', [ 'namespaces' => [ 3000, 0, 3000 ] ] );
		$response = $handler->execute();
		$this->assertSame( 202, $response->getStatusCode() );
		$this->assertSame( 'export-1', json_decode( (string)$response->getBody(), true )['exportId'] );
		$this->assertTrue( $handler->needsWriteAccess() );
	}

	public function testAllResolvesContentNamespaces() {
		$handler = $this->newWriteHandler( $this->createMock( INamespaceExportService::class ), 'start' );
		$body = $handler->parseBodyData( new RequestData( [
			'method' => 'POST',
			'headers' => [ 'Content-Type' => 'application/json' ],
			'bodyContents' => '{"namespaces":"all","token":"test"}'
		] ) );
		$this->assertSame( [ 'namespaces' => [ 0, 3000 ], 'token' => 'test' ], $body );
	}

	/** @dataProvider provideInvalidNamespaces */
	public function testInvalidNamespacesRejected( array $namespaces ) {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->never() )->method( 'start' );
		$handler = $this->newWriteHandler( $service, 'start', [ 'namespaces' => $namespaces ] );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 400 );
		$handler->execute();
	}

	public static function provideInvalidNamespaces(): array {
		return [
			'empty' => [ [] ],
			'talk namespace' => [ [ 0, 1 ] ],
			'unknown namespace' => [ [ 99999 ] ],
			'string' => [ [ '0' ] ],
			'boolean' => [ [ false ] ],
			'fractional' => [ [ 0.5 ] ],
			'negative' => [ [ -1 ] ],
			'nested' => [ [ [ 0 ] ] ],
			'object' => [ [ 'namespace' => 0 ] ]
		];
	}

	/** @dataProvider provideWriteOperations */
	public function testCookieSessionRequiresToken( string $operation ) {
		$service = $this->createMock( INamespaceExportService::class );
		// Map operation names to actual method names
		$methodName = match ( $operation ) {
			'cancel-namespace' => 'cancelNamespace',
			'delete-namespace' => 'deleteNamespace',
			default => $operation
		};
		$service->expects( $this->never() )->method( $methodName );
		$handler = $this->newWriteHandler( $service, $operation, [], true, false );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 403 );
		$handler->execute();
	}

	public static function provideWriteOperations(): array {
		return [ [ 'start' ], [ 'cancel' ], [ 'delete' ], [ 'cancel-namespace' ], [ 'delete-namespace' ] ];
	}

	public function testCookieSessionAcceptsValidToken() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( 'cancel' )->with( 'export-1' )
			->willReturn( [ 'state' => 'cancelling' ] );
		$token = new Token( 'secret', '' );
		$handler = $this->newWriteHandler( $service, 'cancel', [ 'token' => (string)$token ], true, false, $token );
		$this->assertSame( 202, $handler->execute()->getStatusCode() );
	}

	public function testDeleteReturnsNoContent() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( 'delete' )->with( 'export-1' );
		$handler = $this->newWriteHandler( $service, 'delete' );
		$this->assertSame( 204, $handler->execute()->getStatusCode() );
	}

	public function testNamespaceCancelTargetsOnlyRequestedNamespace() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( 'cancelNamespace' )->with( 'export-1', 3000 )
			->willReturn( [ 'state' => 'running' ] );
		$handler = $this->newWriteHandler( $service, 'cancel-namespace', [], true, true, null,
			[ 'namespaceId' => 3000 ] );
		$this->assertSame( 202, $handler->execute()->getStatusCode() );
	}

	public function testNamespaceDeleteTargetsOnlyRequestedNamespace() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( 'deleteNamespace' )->with( 'export-1', 3000 );
		$handler = $this->newWriteHandler( $service, 'delete-namespace', [], true, true, null,
			[ 'namespaceId' => 3000 ] );
		$this->assertSame( 204, $handler->execute()->getStatusCode() );
	}

	public function testNamespaceLogContainsOnlyRequestedNamespace() {
		$path = tempnam( sys_get_temp_dir(), 'pdfcreator-ns-log-' );
		$this->assertNotFalse( $path );
		$other = json_encode( [ 'event' => 'document-completed', 'namespaceId' => 0 ] ) . "\n";
		$wanted = json_encode( [ 'event' => 'document-completed', 'namespaceId' => 3000 ] ) . "\n";
		file_put_contents( $path, $other . $wanted );
		try {
			$service = $this->createMock( INamespaceExportService::class );
			$service->expects( $this->once() )->method( 'getNamespaceLog' )->with( 'export-1', 3000 )
				->willReturn( [ 'path' => $path, 'filename' => 'namespace-3000.log' ] );
			$response = $this->newReadHandler( $service, 'namespace-log', true,
				[ 'namespaceId' => 3000 ] )->execute();
			$this->assertSame( $wanted, (string)$response->getBody() );
			$this->assertSame( 'text/plain; charset=utf-8', $response->getHeaderLine( 'Content-Type' ) );
			$response->getBody()->close();
		} finally {
			unlink( $path );
		}
	}

	/** @dataProvider provideDownloads */
	public function testDownloadsAreStreamed( string $operation, string $method, array $arguments, string $type ) {
		$service = $this->createMock( INamespaceExportService::class );
		$service->expects( $this->once() )->method( $method )->with( ...$arguments )
			->willReturn( [ 'path' => __FILE__, 'filename' => 'Test export.txt' ] );
		$response = $this->newReadHandler( $service, $operation )->execute();
		$this->assertSame( $type, $response->getHeaderLine( 'Content-Type' ) );
		$this->assertSame( 'nosniff', $response->getHeaderLine( 'X-Content-Type-Options' ) );
		$this->assertSame( 'private, no-store', $response->getHeaderLine( 'Cache-Control' ) );
		$this->assertStringContainsString( "filename*=UTF-8''Test%20export.txt",
			$response->getHeaderLine( 'Content-Disposition' ) );
		$this->assertSame( file_get_contents( __FILE__ ), (string)$response->getBody() );
		$response->getBody()->close();
	}

	public static function provideDownloads(): array {
		return [
			[ 'archive', 'getArchive', [ 'export-1', 'file-1' ], 'application/zip' ],
			[ 'log', 'getLog', [ 'export-1' ], 'text/plain; charset=utf-8' ]
		];
	}

	public function testMissingFileReturnsNotFound() {
		$service = $this->createMock( INamespaceExportService::class );
		$service->method( 'getArchive' )->willReturn( [
			'path' => __FILE__ . '.missing', 'filename' => 'missing.zip'
		] );
		$this->expectException( HttpException::class );
		$this->expectExceptionCode( 404 );
		$this->newReadHandler( $service, 'archive' )->execute();
	}

	private function newReadHandler(
		INamespaceExportService $service,
		string $operation,
		bool $allowed = true,
		array $params = []
	): NamespaceExportReadHandler&MockObject {
		$service->method( 'isEnabled' )->willReturn( true );
		$handler = $this->getMockBuilder( NamespaceExportReadHandler::class )
			->setConstructorArgs( [ $service, $operation ] )
			->onlyMethods(
				[ 'getAuthority', 'getValidatedParams', 'getResponseFactory' ]
			)->getMock();
		$this->configureHandler( $handler, $allowed, $params );
		return $handler;
	}

	private function newWriteHandler(
		INamespaceExportService $service,
		string $operation,
		array $body = [],
		bool $allowed = true,
		bool $safeAgainstCsrf = true,
		?Token $token = null,
		array $params = []
	): NamespaceExportWriteHandler&MockObject {
		$service->method( 'isEnabled' )->willReturn( true );
		$namespaceInfo = $this->createMock( NamespaceInfo::class );
		$namespaceInfo->method( 'getContentNamespaces' )
			->willReturn( [ 0, 3000 ] );
		$handler = $this->getMockBuilder( NamespaceExportWriteHandler::class )
			->setConstructorArgs( [ $service, $namespaceInfo, $operation ] )
			->onlyMethods( [
				'getAuthority', 'getValidatedParams', 'getValidatedBody',
				'getResponseFactory', 'getSession'
			] )->getMock();
		$this->configureHandler( $handler, $allowed, $params );
		$handler->method( 'getValidatedBody' )->willReturn( $body );
		$provider = $this->createMock( SessionProvider::class );
		$provider->method( 'safeAgainstCsrf' )
			->willReturn( $safeAgainstCsrf );
		$session = $this->createMock( Session::class );
		$session->method( 'getProvider' )
			->willReturn( $provider );
		$session->method( 'getUser' )
			->willReturn( $this->createMock( User::class ) );
		$session->method( 'hasToken' )
			->willReturn( $token !== null );
		if ( $token !== null ) {
			$session->method( 'getToken' )->willReturn( $token );
		}
		$handler->method( 'getSession' )->willReturn( $session );
		return $handler;
	}

	private function configureHandler(
		NamespaceExportHandler&MockObject $handler,
		bool $allowed,
		array $params = []
	): void {
		$authority = $this->createMock( Authority::class );
		$authority->method( 'isAllowed' )
			->with( NamespaceExportHandler::RIGHT )
			->willReturn( $allowed );
		$authority->method( 'getUser' )
			->willReturn( $this->createMock( User::class ) );
		$handler->method( 'getAuthority' )->willReturn( $authority );
		$handler->method( 'getValidatedParams' )->willReturn( array_merge( [
			'exportId' => 'export-1',
			'fileId' => 'file-1',
			'namespaceId' => 0
		], $params ) );
		$handler->method( 'getResponseFactory' )
			->willReturn( new ResponseFactory( [] ) );
	}
}
