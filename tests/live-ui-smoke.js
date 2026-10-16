/**
 * Node smoke checks for Predictive Search live UI markup (no browser).
 * Run: node tests/live-ui-smoke.js
 */
var fs = require( 'fs' );
var path = require( 'path' );
var root = path.join( __dirname, '..' );
var js = fs.readFileSync( path.join( root, 'serp/js/fw-si-live-search.js' ), 'utf8' );
var css = fs.readFileSync( path.join( root, 'serp/css/fw-si-live-search.css' ), 'utf8' );
var fail = 0;

function need( label, hay, needle ) {
	if ( hay.indexOf( needle ) < 0 ) {
		console.error( 'FAIL ' + label + ': missing ' + needle );
		fail += 1;
	}
}

need( 'js', js, 'fw-si-live__scroll' );
need( 'js', js, 'fw-si-live__see-all' );
need( 'js', js, 'syncScrollFade' );
need( 'js', js, 'panel.contains(e.target)' );
need( 'js', js, 'keepScroll' );
need( 'css', css, 'fw-si-live__scroll' );
need( 'css', css, 'fw-si-live__see-all' );
need( 'css', css, 'has-more' );
need( 'css', css, 'mask-image' );
need( 'css', css, 'overscroll-behavior' );

if ( fail ) {
	process.exit( 1 );
}
console.log( 'live-ui-smoke: ok' );
