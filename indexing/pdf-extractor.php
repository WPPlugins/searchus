<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Extract text from PDF attachments for indexing.
 * Tries pdftotext (Poppler) first, then Smalot\PdfParser if pdftotext unavailable or returns empty.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Maximum characters of PDF text to use for indexing (avoids huge token sets).
 */
define( 'FW_SI_PDF_EXTRACT_MAX_CHARS', 300000 );

/**
 * Extract plain text from a PDF file.
 *
 * @param string $file_path Absolute path to the PDF file.
 * @return string Extracted text (empty on failure or unsupported).
 */
function fw_si_extract_pdf_text( string $file_path ): string {
	if ( $file_path === '' || ! is_readable( $file_path ) ) {
		return '';
	}
	if ( ! str_ends_with( strtolower( $file_path ), '.pdf' ) ) {
		return '';
	}

	$text = '';

	// 1. Try pdftotext first (Poppler) — often more reliable for real-world PDFs
	if ( fw_si_proc_open_allowed() ) {
		$text = fw_si_extract_pdf_text_via_pdftotext( $file_path );
		$text = is_string( $text ) ? trim( $text ) : '';
	}

	// 2. Fallback: Smalot\PdfParser when pdftotext unavailable or returned empty
	if ( ( $text === '' ) && class_exists( 'Smalot\PdfParser\Parser' ) ) {
		try {
			$parser = new \Smalot\PdfParser\Parser();
			$pdf    = $parser->parseFile( $file_path );
			$raw    = $pdf->getText();
			if ( $raw !== null && is_string( $raw ) && trim( $raw ) !== '' ) {
				$text = trim( $raw );
			}
		} catch ( \Throwable $e ) {
			fw_si_plugin_diagnostic_log( '[FW_SI] PDF Smalot failed: ' . $e->getMessage() . ' file=' . basename( $file_path ) );
		}
	}

	if ( ! is_string( $text ) || trim( $text ) === '' ) {
		fw_si_plugin_diagnostic_log( '[FW_SI] PDF extraction empty: file=' . basename( $file_path ) . ' (try installing poppler-utils for pdftotext)' );
		return '';
	}

	$text = fw_si_decode_extracted_text( $text );
	$text = preg_replace( '/\s+/', ' ', trim( $text ) );
	if ( strlen( $text ) > FW_SI_PDF_EXTRACT_MAX_CHARS ) {
		$text = substr( $text, 0, FW_SI_PDF_EXTRACT_MAX_CHARS );
	}
	return $text;
}

/**
 * True when PHP may start programs (proc_open exists and is not listed in disable_functions).
 * PHP 8 removes disabled functions; PHP 7.4 keeps them defined, so the ini setting is checked too.
 *
 * @return bool
 */
function fw_si_proc_open_allowed(): bool {
	if ( ! function_exists( 'proc_open' ) ) {
		return false;
	}
	$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );
	return ! in_array( 'proc_open', $disabled, true );
}

/** Transient set when no pdftotext could be started; skipped for a week, then tried again. */
if ( ! defined( 'FW_SI_PDFTOTEXT_MISSING_TRANSIENT' ) ) {
	define( 'FW_SI_PDFTOTEXT_MISSING_TRANSIENT', 'fw_si_pdftotext_missing' );
}

/**
 * Extract PDF text using pdftotext (Poppler) binary.
 * Tries full path /usr/bin/pdftotext first (web server often has minimal PATH), then 'pdftotext'.
 * When neither can be started, remembers that for a week so later PDFs go straight to the built-in parser.
 *
 * @param string $file_path Absolute path to the PDF file.
 * @return string Extracted text or empty.
 */
function fw_si_extract_pdf_text_via_pdftotext( string $file_path ): string {
	static $missing = null;
	if ( $missing === null ) {
		$missing = (bool) get_transient( FW_SI_PDFTOTEXT_MISSING_TRANSIENT );
	}
	if ( $missing ) {
		return '';
	}
	$started    = false;
	$candidates = [ '/usr/bin/pdftotext', 'pdftotext' ];
	foreach ( $candidates as $bin ) {
		// phpcs:disable Generic.PHP.ForbiddenFunctions.Found,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pdftotext subprocess with bypass_shell; fclose closes pipe handles only.
		$p = @proc_open(
			[ $bin, $file_path, '-' ],
			[
				0 => [ 'pipe', 'r' ],
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			null,
			null,
			[ 'bypass_shell' => true ]
		);
		if ( ! is_resource( $p ) ) {
			continue;
		}
		$started = true;
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $p );
		// phpcs:enable Generic.PHP.ForbiddenFunctions.Found,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( is_string( $out ) && trim( $out ) !== '' ) {
			return $out;
		}
	}
	if ( ! $started ) {
		$missing = true;
		set_transient( FW_SI_PDFTOTEXT_MISSING_TRANSIENT, 1, WEEK_IN_SECONDS );
	}
	return '';
}
