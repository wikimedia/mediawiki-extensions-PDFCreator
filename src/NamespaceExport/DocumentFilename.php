<?php

namespace MediaWiki\Extension\PDFCreator\NamespaceExport;

use InvalidArgumentException;
use Normalizer;

class DocumentFilename {

	public const MAX_STEM_BYTES = 180;
	public const MAX_FILENAME_BYTES = 240;

	private const UNSAFE_CHARACTERS = '~[\\\\/:*?"<>|\p{Cc}\p{Cf}]+~u';

	public static function sanitizeTitle( string $title ): string {
		$title = Normalizer::normalize( $title, Normalizer::FORM_C );
		if ( $title === false ) {
			throw new InvalidArgumentException( 'Document title must be valid UTF-8.' );
		}
		$stem = preg_replace( self::UNSAFE_CHARACTERS, '_', $title );
		$stem = preg_replace( '/[\p{Z}\s]+/u', ' ', $stem );
		$stem = trim( $stem, ' .' );
		$stem = str_replace( ' ', '_', $stem );
		$stem = rtrim( mb_strcut( $stem, 0, self::MAX_STEM_BYTES, 'UTF-8' ), ' .' );
		if ( $stem === '' ) {
			$stem = 'Page';
		}
		if ( self::isReserved( $stem ) ) {
			$stem = '_' . $stem;
		}
		return $stem;
	}

	public static function isValid( string $filename ): bool {
		if ( strlen( $filename ) > self::MAX_FILENAME_BYTES || !str_ends_with( $filename, '.pdf' ) ||
			preg_match( self::UNSAFE_CHARACTERS, $filename ) !== 0
		) {
			return false;
		}
		$stem = substr( $filename, 0, -4 );
		return $stem !== '' && trim( $stem, ' .' ) === $stem && !self::isReserved( $stem );
	}

	public static function comparisonKey( string $filename ): string {
		$normalized = Normalizer::normalize( $filename, Normalizer::FORM_C );
		if ( $normalized === false ) {
			throw new InvalidArgumentException( 'Document filename must be valid UTF-8.' );
		}
		return mb_convert_case( $normalized, MB_CASE_FOLD, 'UTF-8' );
	}

	private static function isReserved( string $stem ): bool {
		return preg_match( '/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $stem ) === 1;
	}
}
