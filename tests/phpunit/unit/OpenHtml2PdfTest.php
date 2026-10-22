<?php

namespace MediaWiki\Extension\PDFCreator\Tests\Unit;

use DirectoryIterator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MediaWiki\Config\HashConfig;
use MediaWiki\Extension\PDFCreator\Backend\OpenHtml2Pdf;
use MediaWiki\Extension\PDFCreator\Utility\ExportResources;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;

/**
 * @covers \MediaWiki\Extension\PDFCreator\Backend\OpenHtml2Pdf
 */
class OpenHtml2PdfTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/pdfcreator-backend-test-' . bin2hex( random_bytes( 8 ) );
	}

	protected function tearDown(): void {
		$this->removeDirectory( $this->root );
		parent::tearDown();
	}

	public function testReturnsPdfBytes() {
		$pdf = "%PDF-1.4\n%%EOF\n";
		$backend = $this->backend( [ new Response( 200, [], '{"success":true}' ), new Response( 200, [], $pdf ) ] );
		$this->assertSame( $pdf, $backend->create( $this->resources() ) );
	}

	public function testRejectsEmptyRendererResponse() {
		$backend = $this->backend( [ new Response( 200, [], '{"success":true}' ), new Response( 200 ) ] );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'PDF renderer returned an empty response (HTTP 200).' );
		$backend->create( $this->resources() );
	}

	public function testRejectsUnexpectedRendererStatus() {
		$backend = $this->backend( [ new Response( 200, [], '{"success":true}' ), new Response( 204 ) ] );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'PDF renderer returned HTTP 204 instead of HTTP 200.' );
		$backend->create( $this->resources() );
	}

	/** @dataProvider provideRejectedUploads */
	public function testRejectedUploadStopsRenderingAndCleansTemporaryHtml( string $body ) {
		$backend = $this->backend( [ new Response( 200, [], $body ) ] );
		$resources = $this->resources();
		try {
			$backend->create( $resources );
			$this->fail( 'Expected rejected upload to stop rendering.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( 'PDF renderer rejected asset upload', $exception->getMessage() );
		}
		$this->assertFileDoesNotExist( $this->root . '/cache/PDFCreator/' . md5( $resources->getHtml() ) . '.html' );
	}

	public static function provideRejectedUploads(): array {
		return [
			'failure' => [ '{"success":false}' ],
			'missing success' => [ '{}' ],
			'invalid JSON' => [ 'invalid' ]
		];
	}

	private function backend( array $responses ): OpenHtml2Pdf {
		$backend = new OpenHtml2Pdf( new HashConfig( [
			'UploadDirectory' => $this->root,
			'PDFCreatorOpenHtml2PdfServiceUrl' => 'http://renderer.invalid',
			'PDFCreatorOpenHtml2PdfUploadThresholdSize' => 52428800,
			'PDFCreatorOpenHtml2PdfUploadThresholdCount' => 20
		] ), new NullLogger() );
		$client = new Client( [ 'handler' => HandlerStack::create( new MockHandler( $responses ) ) ] );
		( new ReflectionProperty( OpenHtml2Pdf::class, 'guzzle' ) )->setValue( $backend, $client );
		return $backend;
	}

	private function resources(): ExportResources {
		return new ExportResources( '<html><body>Example</body></html>', [], [], [] );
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
