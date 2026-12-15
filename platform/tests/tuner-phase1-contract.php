<?php
declare( strict_types=1 );

/**
 * DelKook tuner Phase 1 source contract.
 *
 * Static, offline checks for the synthetic audio proof modules, dependency
 * provenance, privacy/teardown boundaries and the forbidden production-surface
 * claims. This does not replace real recordings, teacher review or device
 * evidence (those remain blocked and are recorded in the Phase 1 document).
 */

$root = dirname( __DIR__, 2 );
$failures = array();
$assert = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $label;
	}
};

$tunerFiles = array(
	'theme/assets/js/tuner/tuning-math.js',
	'theme/assets/js/tuner/signal-quality.js',
	'theme/assets/js/tuner/spectral-check.js',
	'theme/assets/js/tuner/detector-adapter.js',
	'theme/assets/js/tuner/tuning-session.js',
	'theme/assets/js/tuner/capture-controller.js',
	'theme/assets/js/tuner/reference-tone.js',
	'platform/src/Tuner/TuningMath.php',
);
foreach ( $tunerFiles as $relative ) {
	$assert( is_file( $root . '/' . $relative ), 'missing source ' . $relative );
}

$vendorExpected = array(
	'theme/assets/js/vendor/pitchy/fft.js' => '8d2fd1f37385f571fbc8ea7cf43f967fc9f4349ef466f7ab5ca88b3b6a32536d',
	'theme/assets/js/vendor/pitchy/index.js' => '443e3c6797c72ce54dab9fa551a80f80b84cba136812d984683035888d0889ab',
	'theme/assets/js/vendor/pitchy/LICENSE-pitchy.txt' => '3dd8c40c5b5a0ee4c79be3ecd0499e8fefebf002ebcff4170c419168278f97cd',
	'theme/assets/js/vendor/pitchy/LICENSE-fft.js.txt' => '5066d62ece8979521221f245e1e8c103cc4d67f8b507dae069efe022f028e59a',
);
foreach ( $vendorExpected as $relative => $sha256 ) {
	$path = $root . '/' . $relative;
	$assert( is_file( $path ), 'missing vendored file ' . $relative );
	if ( is_file( $path ) ) {
		$assert( hash_file( 'sha256', $path ) === $sha256, 'vendor integrity mismatch ' . $relative );
	}
}
$pitchy = (string) @file_get_contents( $root . '/theme/assets/js/vendor/pitchy/index.js' );
$fft = (string) @file_get_contents( $root . '/theme/assets/js/vendor/pitchy/fft.js' );
$assert( str_contains( $pitchy, 'import FFT from "./fft.js";' ), 'pitchy relative self-hosted import' );
$assert( ! str_contains( $pitchy, 'from "fft.js"' ), 'pitchy must not use bare specifier' );
$assert( str_contains( $fft, 'export default FFT;' ), 'fft.js ESM default export' );
$assert( str_contains( (string) @file_get_contents( $root . '/theme/assets/js/vendor/pitchy/LICENSE-pitchy.txt' ), 'Permission is hereby granted' ), 'pitchy MIT license text' );
$assert( str_contains( (string) @file_get_contents( $root . '/theme/assets/js/vendor/pitchy/LICENSE-fft.js.txt' ), 'MIT License' ), 'fft.js MIT license text' );

$sourceChars = '';
foreach ( $tunerFiles as $relative ) {
	$contents = (string) @file_get_contents( $root . '/' . $relative );
	$sourceChars .= "\n" . $contents;
}
// Strip comments so privacy assertions test executable source, not prose.
$executable = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $sourceChars );
$assert( is_string( $executable ), 'comment stripping' );
$forbiddenNetwork = array( 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'WebSocket', 'EventSource' );
foreach ( $forbiddenNetwork as $needle ) {
	$assert( ! str_contains( $executable, $needle ), 'production tuner source must not use network API: ' . $needle );
}
$forbiddenPersistence = array( 'localStorage', 'sessionStorage', 'indexedDB', 'document.cookie', 'MediaRecorder', 'AudioWorkletNode' );
foreach ( $forbiddenPersistence as $needle ) {
	$assert( ! str_contains( $executable, $needle ), 'production tuner source must not record/persist audio or start worklet: ' . $needle );
}
$forbiddenMechanical = array( 'clockwise', 'counterclockwise', 'tighten', 'loosen', 'turn the peg', 'بچرخان' );
foreach ( $forbiddenMechanical as $needle ) {
	$assert( stripos( $executable, $needle ) === false, 'production tuner source must not emit mechanical peg instructions: ' . $needle );
}

$capture = (string) @file_get_contents( $root . '/theme/assets/js/tuner/capture-controller.js' );
$captureExecutable = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $capture );
$assert( is_string( $captureExecutable ) && ! preg_match( '/\.connect\s*\(\s*[^)]*destination/', $captureExecutable ), 'microphone must never connect to destination' );
$assert( str_contains( $capture, 'source.connect(analyser);' ), 'capture connects source only to analyser' );
$assert( str_contains( $capture, 'getUserMedia' ), 'capture requests permission explicitly' );
$assert( str_contains( $capture, 'sessionToken' ), 'capture guards late permission with session token' );
$assert( str_contains( $capture, 'track.onended' ) && str_contains( $capture, 'track.onmute' ), 'capture handles ended/muted tracks' );
$assert( str_contains( $capture, "win.addEventListener('pagehide'" ) && str_contains( $capture, "doc.addEventListener('visibilitychange'" ), 'capture handles pagehide/background' );

$reference = (string) @file_get_contents( $root . '/theme/assets/js/tuner/reference-tone.js' );
$referenceExecutable = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $reference );
$assert( is_string( $referenceExecutable ), 'reference comment stripping' );
$assert( str_contains( $reference, "oscillator.type = 'sine';" ), 'reference tone is sine oscillator' );
$assert( str_contains( $reference, 'this.stop(' ), 'reference tone stops previous cleanly' );
$assert( ! str_contains( $reference, 'getUserMedia' ), 'reference tone is independent of microphone permission' );
$assert( ! preg_match( '/Tone\.js|tone@|cdn\./i', (string) $referenceExecutable . $pitchy . $fft ), 'no external runtime or CDN dependency' );

$fixtures = json_decode( (string) @file_get_contents( $root . '/platform/tests/fixtures/tuner-tuning-cases.json' ), true );
$scenarios = json_decode( (string) @file_get_contents( $root . '/platform/tests/fixtures/tuner-phase1-synthetic-scenarios.json' ), true );
$assert( is_array( $fixtures ) && is_array( $scenarios ), 'shared fixtures parse' );
$assert( ( $scenarios['dataset_definition']['synthetic_only'] ?? null ) === true, 'scenario manifest is labelled synthetic-only' );
$assert( ! empty( $scenarios['blocked_real_evidence'] ), 'blocked real evidence is listed' );
$assert( ( $scenarios['dataset_definition']['window_size'] ?? null ) === 4096, 'benchmark uses 4096-sample window' );
$assert( ( $scenarios['dataset_definition']['frame_cadence_ms'] ?? null ) === 50, 'benchmark frame cadence recorded' );
$assert( ( $fixtures['validRevision']['revision_id'] ?? '' ) === 'fixture-preset-r1', 'fixture revision id is clearly synthetic' );
$assert( ( $fixtures['validRevision']['preset_id'] ?? '' ) === 'fixture-preset-do-not-publish', 'fixture preset is marked do-not-publish' );
$assert( count( $fixtures['validRevision']['units'] ) === 4, 'fixture has four units' );
$assert( ! is_file( $root . '/package.json' ) && ! is_file( $root . '/composer.json' ), 'no package manager/build pipeline introduced' );

// Production assets must not carry markdown (deployment package forbids *.md).
$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/theme/assets', FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) {
	if ( $file->isFile() && strtolower( $file->getExtension() ) === 'md' ) {
		$failures[] = 'markdown under theme/assets (not shippable): ' . substr( $file->getPathname(), strlen( $root ) + 1 );
	}
}

// The shared fixture must validate identically in PHP.
require_once $root . '/platform/src/Tuner/TuningMath.php';
try {
	$resolved = \Delnavazan\Platform\Tuner\TuningMath::validatePresetRevision( $fixtures['validRevision'] );
	$assert( count( $resolved ) === 4 && abs( $resolved['fixture.string.4'] - 440.0 ) < 1e-9, 'PHP resolves fixture revision' );
} catch ( \Throwable $error ) {
	$failures[] = 'PHP fixture validation threw: ' . $error->getMessage();
}

// Test-only harness must not be inside production paths.
$assert( is_file( $root . '/platform/tests/tuner/harness.html' ), 'disposable harness exists under tests' );
$assert( ! is_file( $root . '/theme/tuner-harness.html' ) && ! is_file( $root . '/platform/tests/tuner/harness.js.md' ), 'harness is test-only' );
$harness = (string) @file_get_contents( $root . '/platform/tests/tuner/harness.html' );
$assert( str_contains( $harness, 'noindex, nofollow' ), 'harness is noindex' );
$assert( str_contains( $harness, 'excluded from the production package' ), 'harness is labelled test-only' );
$assert( is_file( $root . '/docs/engineering/DELKOOK-TUNER-PHASE1-AUDIO-PROOF-20261215.md' ), 'Phase 1 evidence document exists' );

if ( $failures ) {
	fwrite( STDERR, "tuner-phase1-contract failures:\n - " . implode( "\n - ", $failures ) . "\n" );
	exit( 1 );
}
echo "tuner-phase1-contract: OK\n";
