<?php

namespace MediaWiki\Extension\Timeline\Render;

use Throwable;

/**
 * Makes the SVG and the image map of a timeline from its text. Timeline.php runs this in the
 * process of MediaWiki.
 */
final class Renderer {
	/**
	 * @param string $source The text of the timeline
	 * @param string $articlePath The article path of the wiki, with $1 for the title
	 * @return array{svg:string,map:?string,width:int,height:int} The map is null for a
	 *  timeline without links
	 * @throws CompileError For an error in the text of the timeline
	 */
	public static function render( string $source, string $articlePath ): array {
		$compiler = new Compiler( $articlePath );
		$scripts = $compiler->compile( $source );

		$svg = new SvgCanvas( false );
		$plotter = new Plotter( $svg );
		$plotter->run( $scripts['svg'] );
		if ( $plotter->hasTooManyLines() ) {
			// Ploticus stopped drawing: without this, the image would be empty and no error shown
			$compiler->fail( "Too many lines of data to draw. Use fewer PlotData or TextData lines.\n" );
		}
		$svgText = $compiler->fixSvg( $svg->result() );
		[ $width, $height ] = $compiler->checkSvgSize( $svgText );

		$map = new MapCanvas( $scripts['hasMap'] );
		( new Plotter( $map ) )->run( $scripts['map'] );
		// Only a timeline with links has an image map
		$mapText = $map->map();

		return [
			'svg' => $svgText,
			'map' => $mapText === null ? null : Compiler::fixMap( $mapText ),
			'width' => $width,
			'height' => $height,
		];
	}

	/**
	 * A description of an internal error that is safe to show: the class of the exception and
	 * where it came from. Not its message, which can have text from the timeline.
	 */
	public static function describe( Throwable $e ): string {
		$caller = $e->getTrace()[0] ?? [];
		return get_class( $e ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine()
			. ', from ' . basename( $caller['file'] ?? '?' ) . ':' . ( $caller['line'] ?? '?' );
	}
}
