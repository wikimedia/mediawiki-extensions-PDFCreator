<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use DirectoryIterator;
use MediaWiki\Rest\HttpException;
use RuntimeException;

class ExportStore {

	/** Maximum planned PDF documents per namespace chunk read by one render step. */
	public const PLAN_CHUNK_SIZE = 10;

	public function __construct( private readonly ?string $root, private readonly array $publicRoots = [] ) {
	}

	public function checkAvailability(): void {
		$this->root();
	}

	public function create( array $record, array $plan ): void {
		$directory = $this->root() . '/' . $record['exportId'];
		if ( !mkdir( $directory, 0700 ) ) {
			throw new RuntimeException( 'Cannot create namespace export directory.' );
		}
		try {
			$metadata = $plan;
			unset( $metadata['namespaces'] );
			$this->writeJson( $directory . '/plan-meta.json', $metadata );
			$this->writePlanChunks( $directory, $plan );
			$this->writeJson( $directory . '/record.json', $record );
			$this->log( $record['exportId'], [ 'event' => 'created' ] );
		} catch ( \Throwable $exception ) {
			$this->removeDirectory( $directory );
			throw $exception;
		}
	}

	public function get( string $exportId ): array {
		return $this->readJson( $this->directory( $exportId ) . '/record.json' );
	}

	public function getPlan( string $exportId ): array {
		$directory = $this->directory( $exportId );
		$legacyPath = $directory . '/plan.json';
		if ( is_link( $legacyPath ) ) {
			throw new RuntimeException( 'Namespace export plan must not be a symbolic link.' );
		}
		if ( is_file( $legacyPath ) ) {
			return $this->readJson( $legacyPath );
		}
		$plan = $this->getPlanMetadata( $exportId );
		$record = $this->get( $exportId );
		$plan['namespaces'] = [];
		foreach ( $record['namespaces'] as $namespace => $namespaceRecord ) {
			$documents = [];
			for ( $offset = 0; $offset < ( $namespaceRecord['totalDocuments'] ?? 0 );
				$offset += self::PLAN_CHUNK_SIZE
			) {
				foreach ( $this->getPlanChunk( $exportId, (int)$namespace, $offset ) as $document ) {
					$documents[] = $document;
				}
			}
			$plan['namespaces'][$namespace] = $documents;
		}
		return $plan;
	}

	public function getPlanMetadata( string $exportId ): array {
		$directory = $this->directory( $exportId );
		$metadataPath = $directory . '/plan-meta.json';
		if ( is_link( $metadataPath ) ) {
			throw new RuntimeException( 'Namespace export plan metadata must not be a symbolic link.' );
		}
		if ( is_file( $metadataPath ) ) {
			return $this->readJson( $metadataPath );
		}
		$legacyPath = $directory . '/plan.json';
		if ( is_link( $legacyPath ) || !is_file( $legacyPath ) ) {
			throw new RuntimeException( 'Namespace export plan metadata does not exist.' );
		}
		$plan = $this->readJson( $legacyPath );
		$metadata = $plan;
		unset( $metadata['namespaces'] );
		$this->writeJson( $metadataPath, $metadata );
		return $metadata;
	}

	public function getPlanChunk( string $exportId, int $namespace, int $offset ): array {
		if ( $offset < 0 || $offset % self::PLAN_CHUNK_SIZE !== 0 ) {
			throw new RuntimeException( 'Plan chunk offset is invalid.' );
		}
		$directory = $this->directory( $exportId );
		$chunkPath = $directory . '/plan-' . $namespace . '-' . intdiv( $offset, self::PLAN_CHUNK_SIZE ) . '.json';
		if ( is_link( $chunkPath ) ) {
			throw new RuntimeException( 'Namespace export plan chunk must not be a symbolic link.' );
		}
		if ( is_file( $chunkPath ) ) {
			return $this->readJson( $chunkPath );
		}
		$legacyPath = $directory . '/plan.json';
		if ( is_link( $legacyPath ) || !is_file( $legacyPath ) ) {
			throw new RuntimeException( 'Namespace export plan chunk does not exist.' );
		}
		$plan = $this->readJson( $legacyPath );
		$this->writePlanChunks( $directory, $plan );
		if ( is_file( $chunkPath ) ) {
			return $this->readJson( $chunkPath );
		}
		return array_slice( $plan['namespaces'][$namespace] ?? [], $offset, self::PLAN_CHUNK_SIZE );
	}

	public function listExports(): array {
		$records = [];
		foreach ( new DirectoryIterator( $this->root() ) as $entry ) {
			if ( !$entry->isDir() || $entry->isLink() || !preg_match( '/^[a-f0-9]{32}$/D', $entry->getFilename() ) ) {
				continue;
			}
			if ( is_file( $entry->getPathname() . '/record.json' ) ) {
				$records[] = $this->get( $entry->getFilename() );
			}
		}
		usort( $records, static fn ( array $first, array $second ) =>
			strcmp( $second['createdAt'], $first['createdAt'] ) );
		return $records;
	}

	public function update( string $exportId, callable $update ): array {
		$directory = $this->directory( $exportId );
		$lock = fopen( $directory . '/record.lock', 'c' );
		if ( !$lock ) {
			throw new RuntimeException( 'Cannot open namespace export lock.' );
		}
		try {
			if ( !flock( $lock, LOCK_EX ) ) {
				throw new RuntimeException( 'Cannot lock namespace export.' );
			}
			$record = $update( $this->readJson( $directory . '/record.json' ) );
			$record['updatedAt'] = gmdate( 'c' );
			$this->writeJson( $directory . '/record.json', $record );
			return $record;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	public function log( string $exportId, array $entry ): void {
		$line = json_encode( [ 'timestamp' => gmdate( 'c' ) ] + $entry,
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( file_put_contents( $this->directory( $exportId ) . '/export.log', $line . "\n",
			FILE_APPEND | LOCK_EX ) === false
		) {
			throw new RuntimeException( 'Cannot write namespace export log.' );
		}
	}

	public function directory( string $exportId ): string {
		if ( !preg_match( '/^[a-f0-9]{32}$/D', $exportId ) ) {
			throw new HttpException( 'Export does not exist.', 404 );
		}
		$path = $this->root() . '/' . $exportId;
		if ( !is_dir( $path ) || is_link( $path ) ) {
			throw new HttpException( 'Export does not exist.', 404 );
		}
		return $path;
	}

	public function workDirectory( string $exportId, ?int $namespace = null ): string {
		$path = $this->directory( $exportId ) . '/work';
		if ( $namespace !== null ) {
			$path .= '/' . $namespace;
		}
		if ( !is_dir( $path ) && !mkdir( $path, 0700, true ) && !is_dir( $path ) ) {
			throw new RuntimeException( 'Cannot create namespace export workspace.' );
		}
		return $path;
	}

	public function cleanWork( string $exportId ): void {
		$this->removeDirectory( $this->directory( $exportId ) . '/work' );
	}

	public function cleanNamespaceWork( string $exportId, int $namespace ): void {
		$this->removeDirectory( $this->directory( $exportId ) . '/work/' . $namespace );
	}

	public function discardNamespaceArtifacts( string $exportId, int $namespace ): void {
		$this->cleanNamespaceWork( $exportId, $namespace );
		$stagedArchive = $this->directory( $exportId ) . '/work/namespace-' . $namespace . '.zip';
		if ( is_file( $stagedArchive ) && !unlink( $stagedArchive ) ) {
			throw new RuntimeException( 'Cannot discard staged namespace archive.' );
		}
	}

	public function deleteArchive( string $exportId, string $filename ): void {
		if ( basename( $filename ) !== $filename ) {
			throw new RuntimeException( 'Invalid namespace archive filename.' );
		}
		$path = $this->directory( $exportId ) . '/' . $filename;
		if ( is_file( $path ) && !unlink( $path ) ) {
			throw new RuntimeException( 'Cannot delete namespace archive.' );
		}
	}

	public function discardArtifacts( string $exportId ): void {
		$this->cleanWork( $exportId );
		foreach ( new DirectoryIterator( $this->directory( $exportId ) ) as $entry ) {
			if ( !$entry->isDir() && str_ends_with( $entry->getFilename(), '.zip' ) &&
				!unlink( $entry->getPathname() )
			) {
				throw new RuntimeException( 'Cannot discard namespace archive.' );
			}
		}
	}

	public function delete( string $exportId ): void {
		$this->removeDirectory( $this->directory( $exportId ) );
	}

	private function root(): string {
		if ( !$this->root || !str_starts_with( $this->root, '/' ) || rtrim( $this->root, '/' ) === '' ) {
			throw new HttpException( 'Namespace export storage directory is not configured correctly.', 503 );
		}
		if ( is_link( $this->root ) ) {
			throw new RuntimeException( 'Namespace export directory must not be a symbolic link.' );
		}
		if ( !is_dir( $this->root ) && !mkdir( $this->root, 0700, true ) && !is_dir( $this->root ) ) {
			throw new RuntimeException( 'Cannot create namespace export storage.' );
		}
		$root = realpath( $this->root );
		if ( $root === false || $root === '/' ) {
			throw new RuntimeException( 'Cannot resolve namespace export storage.' );
		}
		foreach ( $this->publicRoots as $publicRoot ) {
			$publicRoot = $publicRoot !== '' ? realpath( $publicRoot ) : false;
			if ( $publicRoot && ( $root === $publicRoot || str_starts_with( $root, $publicRoot . '/' ) ) ) {
				throw new HttpException( 'Namespace export storage must be outside web-accessible directories.', 503 );
			}
		}
		return $root;
	}

	private function readJson( string $path ): array {
		$content = file_get_contents( $path );
		if ( $content === false ) {
			throw new RuntimeException( 'Cannot read namespace export metadata.' );
		}
		return json_decode( $content, true, 512, JSON_THROW_ON_ERROR );
	}

	private function writeJson( string $path, array $data ): void {
		$temp = $path . '.' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		try {
			if ( file_put_contents( $temp, json_encode( $data, JSON_THROW_ON_ERROR ) ) === false ||
				!rename( $temp, $path )
			) {
				throw new RuntimeException( 'Cannot save namespace export metadata.' );
			}
		} finally {
			if ( is_file( $temp ) ) {
				unlink( $temp );
			}
		}
	}

	private function writePlanChunks( string $directory, array $plan ): void {
		foreach ( $plan['namespaces'] ?? [] as $namespace => $documents ) {
			for ( $offset = 0, $count = count( $documents ); $offset < $count;
				$offset += self::PLAN_CHUNK_SIZE
			) {
				$index = intdiv( $offset, self::PLAN_CHUNK_SIZE );
				$chunk = array_slice( $documents, $offset, self::PLAN_CHUNK_SIZE );
				$this->writeJson( $directory . '/plan-' . $namespace . '-' . $index . '.json', $chunk );
			}
		}
	}

	private function removeDirectory( string $path ): void {
		if ( !is_dir( $path ) ) {
			return;
		}
		foreach ( new DirectoryIterator( $path ) as $entry ) {
			if ( $entry->isDot() ) {
				continue;
			}
			if ( $entry->isDir() && !$entry->isLink() ) {
				$this->removeDirectory( $entry->getPathname() );
			} elseif ( !unlink( $entry->getPathname() ) ) {
				throw new RuntimeException( 'Cannot remove namespace export file.' );
			}
		}
		if ( !rmdir( $path ) ) {
			throw new RuntimeException( 'Cannot remove namespace export directory.' );
		}
	}
}
