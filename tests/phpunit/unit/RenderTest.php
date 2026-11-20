<?php

namespace MediaWiki\Extension\Timeline\Tests\Unit;

use MediaWiki\Extension\Timeline\Render\CompileError;
use MediaWiki\Extension\Timeline\Render\Compiler;
use MediaWiki\Extension\Timeline\Render\MapCanvas;
use MediaWiki\Extension\Timeline\Render\Plotter;
use MediaWiki\Extension\Timeline\Render\SvgCanvas;
use MediaWikiUnitTestCase;

/**
 * Renders the timelines in tests/phpunit/data and compares with the expected output.
 * The compile step of these fixtures matches the former EasyTimeline.pl byte for byte.
 *
 * @covers \MediaWiki\Extension\Timeline\Render\Compiler
 * @covers \MediaWiki\Extension\Timeline\Render\Plotter
 * @covers \MediaWiki\Extension\Timeline\Render\SvgCanvas
 * @covers \MediaWiki\Extension\Timeline\Render\MapCanvas
 */
class RenderTest extends MediaWikiUnitTestCase {

	public static function provideTimelines(): iterable {
		foreach ( glob( __DIR__ . '/../data/*.txt' ) as $file ) {
			yield basename( $file, '.txt' ) => [ substr( $file, 0, -4 ) ];
		}
	}

	/**
	 * @dataProvider provideTimelines
	 */
	public function testRender( string $base ): void {
		$compiler = new Compiler( 'https://example.org/wiki/$1' );
		try {
			$scripts = $compiler->compile( file_get_contents( "$base.txt" ) );
		} catch ( CompileError $e ) {
			$this->assertStringEqualsFile( "$base.err", $e->getMessage() );
			return;
		}
		$svg = new SvgCanvas( false );
		( new Plotter( $svg, 'FreeSans' ) )->run( $scripts['svg'] );
		$this->assertStringEqualsFile( "$base.svg", $compiler->fixSvg( $svg->result() ) );

		$mapCanvas = new MapCanvas( $scripts['hasMap'] );
		( new Plotter( $mapCanvas, 'FreeSans' ) )->run( $scripts['map'] );
		$this->assertStringEqualsFile( "$base.map", Compiler::fixMap( $mapCanvas->map() ?? '' ) );
	}

	public function testSvgWithLinksOnBarsHasNoScript(): void {
		// horizontal.txt has "link:" on a bar. MediaWiki refuses an SVG with a script.
		$compiler = new Compiler( 'https://example.org/wiki/$1' );
		$scripts = $compiler->compile( file_get_contents( __DIR__ . '/../data/horizontal.txt' ) );
		$this->assertTrue( $scripts['hasMap'] );
		$svg = new SvgCanvas( false );
		( new Plotter( $svg, 'FreeSans' ) )->run( $scripts['svg'] );
		$text = $compiler->fixSvg( $svg->result() );
		$this->assertStringNotContainsString( '<script', $text );
		$this->assertDoesNotMatchRegularExpression( '/\son[a-z]+\s*=/i', $text );
		// The link of the bar is in the image map.
		$mapCanvas = new MapCanvas( $scripts['hasMap'] );
		( new Plotter( $mapCanvas, 'FreeSans' ) )->run( $scripts['map'] );
		$this->assertStringContainsString( 'href="https://example.org/b1"',
			Compiler::fixMap( $mapCanvas->map() ?? '' ) );
	}
}
