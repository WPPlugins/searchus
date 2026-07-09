<?php
/**
 * Copyright © 2026 SearchUs by FunnelWon.com
 *
 * Extract text from document attachments (.docx, .doc) for indexing.
 * - .docx: OOXML (ZIP); collect w:t from document.xml, headers, footers, footnotes, endnotes via XMLReader.
 * - .doc: legacy binary; optional antiword or catdoc CLI when available (no pure-PHP OLE parser).
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WordprocessingML namespace for w:t text runs.
 */
define( 'FW_SI_DOCX_W_NS', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );

/**
 * Maximum characters of document text to use for indexing.
 */
define( 'FW_SI_DOCUMENT_EXTRACT_MAX_CHARS', 300000 );

/**
 * Extract plain text from a Word document (.docx or .doc).
 *
 * @param string $file_path Absolute path to the file.
 * @return string Extracted text (empty on failure or unsupported).
 */
function fw_si_extract_document_text( string $file_path ): string {
	if ( $file_path === '' || ! is_readable( $file_path ) ) {
		return '';
	}
	$ext = strtolower( pathinfo( $file_path, PATHINFO_EXTENSION ) );
	if ( $ext === 'docx' ) {
		$text = fw_si_extract_docx_plain_text( $file_path );
	} elseif ( $ext === 'doc' ) {
		$text = fw_si_extract_legacy_doc_plain_text( $file_path );
	} else {
		return '';
	}
	if ( ! is_string( $text ) || $text === '' ) {
		fw_si_plugin_diagnostic_log( '[FW_SI] Document extraction empty: ext=' . $ext . ' file=' . basename( $file_path ) );
		return '';
	}
	$text = function_exists( 'fw_si_decode_extracted_text' ) ? fw_si_decode_extracted_text( $text ) : $text;
	$text = preg_replace( '/\s+/', ' ', trim( $text ) );
	if ( strlen( $text ) > FW_SI_DOCUMENT_EXTRACT_MAX_CHARS ) {
		$text = substr( $text, 0, FW_SI_DOCUMENT_EXTRACT_MAX_CHARS );
	}
	return $text;
}

/**
 * Read OOXML parts from a .docx zip and concatenate plain text.
 *
 * @param string $file_path Absolute path to .docx.
 * @return string Plain text or empty.
 */
function fw_si_extract_docx_plain_text( string $file_path ): string {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return '';
	}
	$zip = new ZipArchive();
	if ( $zip->open( $file_path, ZipArchive::RDONLY ) !== true ) {
		return '';
	}
	$parts = [];
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$name = $zip->getNameIndex( $i );
		if ( ! is_string( $name ) || $name === '' ) {
			continue;
		}
		// Normalize to forward slashes for matching.
		$norm = str_replace( '\\', '/', $name );
		if ( ! preg_match( '#^word/(document\\.xml|header[0-9]+\\.xml|footer[0-9]+\\.xml|footnotes\\.xml|endnotes\\.xml)$#i', $norm ) ) {
			continue;
		}
		$raw = $zip->getFromIndex( $i );
		if ( is_string( $raw ) && $raw !== '' ) {
			$parts[] = $raw;
		}
	}
	$zip->close();
	if ( empty( $parts ) ) {
		// Fallback: single document.xml only (some writers use odd paths).
		$zip = new ZipArchive();
		if ( $zip->open( $file_path, ZipArchive::RDONLY ) === true ) {
			$raw = $zip->getFromName( 'word/document.xml' );
			$zip->close();
			if ( is_string( $raw ) && $raw !== '' ) {
				$parts[] = $raw;
			}
		}
	}
	if ( empty( $parts ) ) {
		return '';
	}
	$out = [];
	foreach ( $parts as $xml ) {
		$chunk = fw_si_docx_xml_collect_wt_text( $xml );
		if ( $chunk !== '' ) {
			$out[] = $chunk;
		}
	}
	return trim( implode( ' ', $out ) );
}

/**
 * Collect text from w:t elements in a WordprocessingML XML fragment (no network entity load).
 *
 * @param string $xml Part content.
 * @return string Space-joined text runs.
 */
function fw_si_docx_xml_collect_wt_text( string $xml ): string {
	$xml = trim( $xml );
	if ( $xml === '' ) {
		return '';
	}
	if ( ! class_exists( 'XMLReader' ) ) {
		return fw_si_docx_xml_collect_wt_text_regex_fallback( $xml );
	}
	libxml_use_internal_errors( true );
	$reader = new XMLReader();
	$ok = @$reader->XML( $xml, null, LIBXML_NONET );
	if ( ! $ok ) {
		libxml_clear_errors();
		return fw_si_docx_xml_collect_wt_text_regex_fallback( $xml );
	}
	$ns     = FW_SI_DOCX_W_NS;
	$paras  = [];
	$cur_p  = '';
	while ( $reader->read() ) {
		if ( $reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'p' && $reader->namespaceURI === $ns ) {
			$cur_p = trim( $cur_p );
			if ( $cur_p !== '' ) {
				$paras[] = $cur_p;
			}
			$cur_p = '';
			continue;
		}
		if ( $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && $reader->namespaceURI === $ns ) {
			$cur_p .= $reader->readString();
		}
	}
	$reader->close();
	libxml_clear_errors();
	$cur_p = trim( $cur_p );
	if ( $cur_p !== '' ) {
		$paras[] = $cur_p;
	}
	$text = trim( implode( "\n", $paras ) );
	if ( $text === '' ) {
		return fw_si_docx_xml_collect_wt_text_regex_fallback( $xml );
	}
	return preg_replace( '/\s+/', ' ', $text );
}

/**
 * Fallback when XMLReader fails (malformed fragment): strip tags loosely (legacy behavior, improved spacing).
 *
 * @param string $xml Raw XML.
 * @return string
 */
function fw_si_docx_xml_collect_wt_text_regex_fallback( string $xml ): string {
	$text = preg_replace( '/<w:p[^>]*>/i', ' ', $xml );
	$text = preg_replace( '/<\/w:p>/i', ' ', $text );
	$text = preg_replace( '/<[^>]+>/', '', $text );
	$text = preg_replace( '/\s+/', ' ', $text );
	return trim( $text );
}

/**
 * Legacy Word .doc (binary): try antiword, then catdoc, when available.
 *
 * @param string $file_path Absolute path.
 * @return string UTF-8 text or empty.
 */
function fw_si_extract_legacy_doc_plain_text( string $file_path ): string {
	if ( ! function_exists( 'proc_open' ) ) {
		return '';
	}
	$safe = $file_path;
	if ( strpos( $safe, "\0" ) !== false ) {
		return '';
	}

	$antiword_bins = [ '/usr/bin/antiword', '/usr/local/bin/antiword', 'antiword' ];
	foreach ( $antiword_bins as $bin ) {
		$text = fw_si_proc_stdout_command( [ $bin, '-m', 'UTF-8.txt', $safe ], 60 );
		if ( is_string( $text ) && trim( $text ) !== '' ) {
			return trim( $text );
		}
	}

	$catdoc_bins = [ '/usr/bin/catdoc', '/usr/local/bin/catdoc', 'catdoc' ];
	foreach ( $catdoc_bins as $bin ) {
		$text = fw_si_proc_stdout_command( [ $bin, '-d', 'utf-8', $safe ], 60 );
		if ( is_string( $text ) && trim( $text ) !== '' ) {
			return trim( $text );
		}
	}

	return '';
}

/**
 * Run a command with argv array; return stdout string or empty.
 *
 * @param string[] $argv Executable + args.
 * @param int      $timeout_sec Timeout in seconds.
 * @return string
 */
function fw_si_proc_stdout_command( array $argv, int $timeout_sec = 60 ): string {
	if ( empty( $argv ) || ! is_string( $argv[0] ) || $argv[0] === '' ) {
		return '';
	}
	// phpcs:disable Generic.PHP.ForbiddenFunctions.Found,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Subprocess with bypass_shell argv array; fclose closes proc_open pipe handles only.
	$p = @proc_open(
		$argv,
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
		return '';
	}
	fclose( $pipes[0] );
	stream_set_blocking( $pipes[1], true );
	stream_set_blocking( $pipes[2], true );
	$out = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $p );
	// phpcs:enable Generic.PHP.ForbiddenFunctions.Found,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return is_string( $out ) ? $out : '';
}
