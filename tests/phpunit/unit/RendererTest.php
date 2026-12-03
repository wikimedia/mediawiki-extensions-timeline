<?php

namespace MediaWiki\Extension\Timeline\Tests\Unit;

use MediaWiki\Extension\Timeline\Render\CompileError;
use MediaWiki\Extension\Timeline\Render\Compiler;
use MediaWiki\Extension\Timeline\Render\Plotter;
use MediaWiki\Extension\Timeline\Render\Renderer;
use MediaWiki\Extension\Timeline\Render\SvgCanvas;
use MediaWikiUnitTestCase;
use RuntimeException;

/**
 * Runs the renderer as Timeline.php does, and tests the parts of the output that the
 * fixtures of RenderTest do not have.
 *
 * @covers \MediaWiki\Extension\Timeline\Render\Renderer
 * @covers \MediaWiki\Extension\Timeline\Render\Compiler
 * @covers \MediaWiki\Extension\Timeline\Render\Plotter
 * @covers \MediaWiki\Extension\Timeline\Render\MapCanvas
 */
class RendererTest extends MediaWikiUnitTestCase {

	private const ARTICLE_PATH = 'https://example.org/wiki/$1';

	private const HEADER = "ImageSize = width:400 height:200\nPlotArea = left:60 right:20 bottom:30 top:20\n"
		. "DateFormat = yyyy\nPeriod = from:1900 till:2000\nTimeAxis = orientation:horizontal\n";

	/**
	 * @return string The error report, as Timeline.php shows it
	 */
	private function renderError( string $source ): string {
		try {
			Renderer::render( $source, self::ARTICLE_PATH );
		} catch ( CompileError $e ) {
			return $e->getMessage();
		}
		$this->fail( 'The timeline was rendered' );
	}

	public function testRegexFailureIsInternalError(): void {
		// A line that is too long for a regular expression of the compiler. Without the check
		// in Regex, the compiler ignored the line and made an image. The line is too long for the
		// limit below, which is lower than the limit of the wiki farm.
		$source = file_get_contents( __DIR__ . '/../data/horizontal.txt' ) . "\nTextData =\n  pos:(10,10) text:\""
			. str_repeat( '~', 1500000 ) . "\"\n";
		$limit = ini_set( 'pcre.backtrack_limit', '1000000' );
		try {
			Renderer::render( $source, self::ARTICLE_PATH );
			$this->fail( 'The timeline was rendered' );
		} catch ( RuntimeException $e ) {
			$description = Renderer::describe( $e );
			$this->assertStringContainsString( 'RuntimeException at Regex.php', $description );
			$this->assertStringNotContainsString( '~~~', $description );
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit );
		}
	}

	public static function provideTotalText(): iterable {
		// A Define makes each text much longer than its line of the source
		yield 'under the limits' => [ str_repeat( 'a', 100 ) . '~', 20, null ];
		yield 'too long' => [ str_repeat( 'a', 999 ), 26, 'longer than 500000 characters in total' ];
		yield 'too many segments' => [ str_repeat( 'a~', 25 ), 11, 'more than 5000 segments in total' ];
	}

	/**
	 * @dataProvider provideTotalText
	 */
	public function testTotalTextIsLimited( string $define, int $lines, ?string $error ): void {
		$text = str_repeat( '$a', 20 );
		$source = self::HEADER . "Define \$a = $define\nPlotData =\n"
			. str_repeat( "  bar:A from:1900 till:2000 text:$text\n", $lines );
		if ( $error !== null ) {
			$this->assertStringContainsString( $error, $this->renderError( $source ) );
		} else {
			$this->assertSame( 400, Renderer::render( $source, self::ARTICLE_PATH )['width'] );
		}
	}

	public function testLongExpansionIsNotBuilt(): void {
		// One line that would have 90 MB after the expansion of its Defines
		$source = self::HEADER . 'Define $a = ' . str_repeat( 'a', 990 ) . "\nPlotData =\n"
			. '  bar:A from:1900 till:2000 text:' . str_repeat( '$a', 90000 ) . "\n";
		memory_reset_peak_usage();
		$before = memory_get_peak_usage();
		$this->assertStringContainsString( 'longer than 2000000 characters after the expansion',
			$this->renderError( $source ) );
		$this->assertLessThan( 20 * 1024 * 1024, memory_get_peak_usage() - $before );
	}

	public function testPointsOutsideOfImage(): void {
		// The error has the points as integers. No warning of PHP for a number that is no int.
		$error = $this->renderError( self::HEADER
			. "LineData =\n  points:(99999999999999999999,10)(20,20) color:red\n" );
		$this->assertStringContainsString( 'does not fit in image', $error );
	}

	public static function provideDataLines(): iterable {
		yield 'under the limit of ploticus' => [ 4900, null ];
		yield 'over the limit of ploticus' => [ 5000, 'Too many lines of data to draw' ];
	}

	/**
	 * Ploticus stops drawing at its limit on the lines of a proc, and the image would be empty.
	 *
	 * @dataProvider provideDataLines
	 */
	public function testTooManyDataLinesAreAnError( int $lines, ?string $error ): void {
		$source = self::HEADER . "PlotData =\n" . str_repeat( "  bar:A from:1900 till:1950 color:red\n", $lines );
		if ( $error !== null ) {
			$this->assertStringContainsString( $error, $this->renderError( $source ) );
		} else {
			$svg = Renderer::render( $source, self::ARTICLE_PATH )['svg'];
			$this->assertGreaterThanOrEqual( $lines, substr_count( $svg, '<path' ) );
		}
	}

	public static function provideLargeTexts(): iterable {
		yield 'large size' => [ 'fontsize:15000 text:"one~two~three"' ];
		yield 'size with an exponent' => [ 'fontsize:1e30 text:"one~two~three"' ];
		yield 'infinite size' => [ 'fontsize:1e5000 text:"one~two~three"' ];
		yield 'many large lines' => [ 'fontsize:100 text:"' . str_repeat( 'W', 70 ) . str_repeat( '~W', 70 ) . '"' ];
	}

	/**
	 * Like the PNG, the SVG is cropped to the image: text does not make it larger.
	 *
	 * @dataProvider provideLargeTexts
	 */
	public function testLargeTextDoesNotExtendSvg( string $attributes ): void {
		$result = Renderer::render( self::HEADER . "PlotData =\n  bar:A from:1900 till:2000 $attributes\n",
			self::ARTICLE_PATH );
		$this->assertSame( [ 400, 200 ], [ $result['width'], $result['height'] ] );
	}

	public function testRendersSvgAndMap(): void {
		// horizontal.txt has links: the image map has them
		$result = Renderer::render( file_get_contents( __DIR__ . '/../data/horizontal.txt' ), self::ARTICLE_PATH );
		$this->assertSame( [ 700, 220 ], [ $result['width'], $result['height'] ] );
		$this->assertStringContainsString( 'href="https://example.org/b1"', $result['map'] );
		// The font of the Chart extension
		$this->assertStringContainsString( '&ff;sans-serif;', $result['svg'] );
	}

	public function testNoMapWithoutLinks(): void {
		$result = Renderer::render( self::HEADER . "PlotData =\n  bar:A from:1900 till:2000 text:Label\n",
			self::ARTICLE_PATH );
		$this->assertStringContainsString( 'Label', $result['svg'] );
		$this->assertNull( $result['map'] );
	}

	public function testLegendColumnWithNoEntries(): void {
		// Three columns for two entries: the last column has no entries
		$source = <<<'TIMELINE'
ImageSize  = width:600 height:200
PlotArea   = left:50 right:50 bottom:80 top:20
DateFormat = yyyy
Period     = from:1900 till:2000
TimeAxis   = orientation:horizontal
Legend     = orientation:vertical columns:3 position:bottom
Colors =
  id:first  value:red  legend:FirstEntry
  id:second value:blue legend:SecondEntry
PlotData =
  bar:a from:1900 till:1950 color:first
  bar:b from:1950 till:2000 color:second
TIMELINE;
		$compiler = new Compiler( self::ARTICLE_PATH );
		$scripts = $compiler->compile( $source );
		$svg = new SvgCanvas( false );
		( new Plotter( $svg ) )->run( $scripts['svg'] );
		$text = $compiler->fixSvg( $svg->result() );
		$this->assertSame( 1, substr_count( $text, 'FirstEntry' ) );
		$this->assertSame( 1, substr_count( $text, 'SecondEntry' ) );
	}
}
