<?php

namespace MediaWiki\Extension\Timeline\Render;

/**
 * The HTML image map of the links of a timeline. Nothing is drawn: the regions are in the
 * pixels of the SVG, which has the pixel grid of the PNG that the ploticus GD driver
 * (grgd.c) made, and the map crops them like that driver cropped the PNG.
 */
final class MapCanvas extends Canvas {
	/** Pixels per inch */
	private const DPI = 100;

	private int $width = 0;
	private int $height = 0;
	private float $scaleX = 1.0;
	private float $scaleY = 1.0;
	private string $curColorName = '';
	private ?string $map = null;

	public function begin( float $width, float $height ): void {
		$this->width = self::trunc( $width * self::DPI );
		$this->height = self::trunc( $height * self::DPI );
		$this->scaleX = $this->width / $width;
		$this->scaleY = $this->height / $height;
		$this->color( 'white' );
		$this->color( 'black' );
	}

	public function moveTo( float $x, float $y ): void {
	}

	public function lineTo( float $x, float $y ): void {
	}

	/**
	 * Filled rectangle (PLG_gifrect).
	 */
	public function rect( float $x1, float $y1, float $x2, float $y2, string $color ): void {
		$this->color( $color );
	}

	public function text( string $align, string $s ): void {
	}

	public function color( string $color ): string {
		if ( $color === $this->curColorName ) {
			return $color;
		}
		$this->curColorName = $color;
		return strtr( $color, '(),/:|-', '       ' );
	}

	public function textSize( int $points ): void {
	}

	public function lineWidth( float $width ): void {
	}

	public function mapPoint( float $x, float $y ): array {
		return [ $this->px( $x ), $this->py( $y ) ];
	}

	/**
	 * Crop to the bounding box and write the image map.
	 */
	public function finish( float $x1, float $y1, float $x2, float $y2, array $regions ): void {
		if ( $x2 < -998 && $y2 < -998 ) {
			// nothing drawn
			return;
		}
		$x1 = max( $x1, 0.0 );
		$y1 = max( $y1, 0.0 );
		if ( $x2 > $this->width / (float)self::DPI || $x2 < 0.0 ) {
			$x2 = $this->width / (float)self::DPI;
		}
		if ( $y2 > $this->height / (float)self::DPI || $y2 < 0.0 ) {
			$y2 = $this->height / (float)self::DPI;
		}
		$left = $this->px( $x1 );
		$top = $this->py( $y2 );
		if ( $this->py( $y1 ) - $top < 10 || $this->px( $x2 ) - $left < 10 || !$regions ) {
			return;
		}
		$this->map = '';
		foreach ( array_reverse( $regions ) as [ $url, $title, $rx1, $ry1, $rx2, $ry2 ] ) {
			[ $url, $target ] = self::splitTarget( $url );
			$this->map .= '<area shape="rect" ' . ( $url === '' ? 'nohref ' : "href=\"$url\"" )
				. sprintf( ' coords="%d,%d,%d,%d" ', $rx1 - $left, $ry1 - $top, $rx2 - $left, $ry2 - $top )
				. ( $title !== '' ? "title=\"$title\" alt=\"$title\" $target />\n" : "alt=\"\" $target />\n" );
		}
	}

	public function map(): ?string {
		return $this->map;
	}

	private function px( float $x ): int {
		return self::trunc( $x * $this->scaleX );
	}

	private function py( float $y ): int {
		return $this->height - self::trunc( $y * $this->scaleY );
	}
}
