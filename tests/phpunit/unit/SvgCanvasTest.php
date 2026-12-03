<?php

namespace MediaWiki\Extension\Timeline\Tests\Unit;

use MediaWiki\Extension\Timeline\Render\Compiler;
use MediaWiki\Extension\Timeline\Render\Plotter;
use MediaWiki\Extension\Timeline\Render\SvgCanvas;
use MediaWikiUnitTestCase;

/**
 * The color forms of ploticus that the fixtures of RenderTest do not have, and the style
 * of the Chart extension.
 *
 * @covers \MediaWiki\Extension\Timeline\Render\SvgCanvas
 * @covers \MediaWiki\Extension\Timeline\Render\Plotter
 */
class SvgCanvasTest extends MediaWikiUnitTestCase {

	public static function provideColors(): array {
		return [
			'hex' => [ 'xff8000' ],
			'gray level' => [ '0.5' ],
			'rgb with a value that is no number' => [ 'rgb(1,a,0)' ],
		];
	}

	/**
	 * @dataProvider provideColors
	 */
	public function testColor( string $color ): void {
		$canvas = new SvgCanvas( false );
		$canvas->begin( 2.0, 1.0 );
		$this->assertIsString( $canvas->color( $color ) );
		$canvas->finish( 0.0, 0.0, 2.0, 1.0, [] );
		$this->assertStringEndsWith( "</svg>\n", $canvas->result() );
	}

	private static function render( string $source ): string {
		$compiler = new Compiler( 'https://example.org/wiki/$1' );
		$svg = new SvgCanvas( false );
		( new Plotter( $svg ) )->run( $compiler->compile( $source )['svg'] );
		return $compiler->fixSvg( $svg->result() );
	}

	public function testStyleOfChartExtension(): void {
		$svg = self::render( "ImageSize = width:400 height:200\n"
			. "PlotArea = left:60 right:20 bottom:60 top:20\n"
			. "DateFormat = yyyy\nPeriod = from:1900 till:2000\nTimeAxis = orientation:horizontal\n"
			. "ScaleMajor = unit:year increment:50 start:1900\n"
			. "Colors =\n  id:own value:rgb(0.2,0.6,0.2) legend:Own\n"
			. "Legend = left:60 top:30\n"
			. "PlotData =\n  bar:A from:1900 till:1950 color:own text:Label\n"
			. "  bar:B from:1950 till:2000 color:own text:[[Link]]\n" );
		$this->assertStringContainsString( '&ff;sans-serif;', $svg );
		$this->assertStringNotContainsString( 'Helvetica', $svg );
		// The default black is the Codex base color, and the subtle color for the lines of the axes.
		// The text of the axes stays in the base color, for its contrast on a colored background.
		$this->assertStringNotContainsString( '#000000', $svg );
		$this->assertStringContainsString( '<g style="fill:#202122;stroke:#202122;', $svg );
		$this->assertMatchesRegularExpression(
			'/<g style="stroke:#54595d;[^"]*">\n(?:(?!<\/g>).*\n)*<text [^>]*>1950</', $svg );
		$this->assertStringNotContainsString( 'fill:#54595d', $svg );
		// The color of the timeline stays
		$this->assertStringContainsString( 'fill="#339933"', $svg );
		// A legend swatch has round corners
		$this->assertMatchesRegularExpression( '/<rect [^>]* rx="2" fill="#339933"/', $svg );
		// A link has the dark Codex link color, for its contrast on the light colors of bars
		$this->assertStringContainsString( '<a style="fill:#233566;"', $svg );
	}
}
