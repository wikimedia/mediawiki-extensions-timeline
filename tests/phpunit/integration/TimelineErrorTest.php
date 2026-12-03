<?php

namespace MediaWiki\Extension\Timeline\Tests\Integration;

use ExcimerTimer;
use MediaWiki\Extension\Timeline\Timeline;
use MediaWiki\Extension\Timeline\TimelineException;
use MediaWiki\MainConfigNames;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use ReflectionClass;
use Wikimedia\FileBackend\MemoryFileBackend;
use Wikimedia\Stats\StatsFactory;

/**
 * What Timeline.php does around the renderer: the limits, the error report, the image map,
 * and the stored files.
 *
 * @covers \MediaWiki\Extension\Timeline\Timeline
 */
class TimelineErrorTest extends MediaWikiIntegrationTestCase {

	private const REPORT_START = "<p>EasyTimeline 1.90</p><p><b>Timeline generation failed: 1 error found</b></p>\n";

	/** Message timeline-compilererr */
	private const COMPILER_ERROR = 'Unable to compile EasyTimeline input';

	/**
	 * @param string $method Private method of Timeline that throws
	 * @param mixed ...$args
	 */
	private function getException( string $method, ...$args ): TimelineException {
		try {
			( new ReflectionClass( Timeline::class ) )->getMethod( $method )->invoke( null, ...$args );
		} catch ( TimelineException $e ) {
			return $e;
		}
		$this->fail( "$method did not throw" );
	}

	public function testAmpersandInMapIsEscaped(): void {
		// As the renderer writes it: "&" as it is, "<" as "&lt;"
		$map = ( new ReflectionClass( Timeline::class ) )->getMethod( 'fixMap' )->invoke( null,
			'<map name="timeline_x">'
			. '<area shape="rect" href="https://example.org/?a=1&b=2" coords="1,2,3,4" title="A&B" alt="A&B" />'
			. '<area shape="rect" href="https://example.org/wiki/A%3CB" coords="1,2,3,4" title="A&lt;B" alt="" />'
			. '</map>' );
		$this->assertStringContainsString( 'href="https://example.org/?a=1&amp;b=2"', $map );
		$this->assertStringContainsString( 'title="A&amp;B"', $map );
		$this->assertStringContainsString( 'title="A&lt;B"', $map );
	}

	public function testErrorReportIsNotParsedAsWikitext(): void {
		// The report quotes the line of the timeline that has the error
		$html = $this->getException( 'throwRawException', self::REPORT_START
			. "Line 1: ImageSize = width:{{lc:MARKER}} height:100<br>\n"
			. "- ImageSize attribute &#39;width&#39; invalid.<br><br>" )->getHtml();
		$this->assertStringNotContainsString( 'marker', $html );
		$this->assertStringContainsString( 'width:{{lc:MARKER}} height:100<br />', $html );
		$this->assertStringContainsString( self::COMPILER_ERROR, $html );
		$this->assertStringContainsString( 'Timeline generation failed: 1 error found', $html );
		$this->assertStringContainsString( 'attribute &#039;width&#039; invalid', $html );
	}

	public function testErrorReportIsEscaped(): void {
		$html = $this->getException( 'throwRawException', self::REPORT_START
			. 'Line 1: &#60;b&#62;MARKER&#60;/b&#62; &#38;lt;<br>' )->getHtml();
		$this->assertStringContainsString( 'Line 1: &lt;b&gt;MARKER&lt;/b&gt; &amp;lt;<br />', $html );
	}

	public function testLongErrorReportIsCut(): void {
		$limit = 64 * 1024;
		$report = self::REPORT_START . 'Line 1: ' . str_repeat( 'y', $limit ) . 'MARKER';
		$html = $this->getException( 'throwRawException', $report )->getHtml();
		$this->assertStringNotContainsString( 'MARKER', $html );
		$this->assertLessThan( $limit + 1024, strlen( $html ) );
		$this->assertStringContainsString( 'Timeline generation failed: 1 error found', $html );
		$this->assertStringContainsString( "yyyy<br />\n...</div>", $html );
	}

	/**
	 * @return string The HTML of a timeline from Timeline::onTagHook(), rendered and stored in
	 *  a MemoryFileBackend
	 */
	private function tagHtml( string $source, float $secondsUsed = 0 ): string {
		$this->overrideConfigValue( MainConfigNames::FileExtensions, [ 'svg' ] );
		$parser = $this->getServiceContainer()->getParserFactory()->create();
		$parser->startExternalParse( Title::makeTitle( NS_MAIN, 'Timeline' ),
			ParserOptions::newFromAnon(), Parser::OT_HTML );
		if ( $secondsUsed ) {
			$parser->getOutput()->setExtensionData( 'timeline-render-seconds', $secondsUsed );
		}
		$this->backend = new MemoryFileBackend( [ 'name' => 'timeline', 'wikiId' => 'test' ] );
		$class = new ReflectionClass( Timeline::class );
		$class->setStaticPropertyValue( 'backend', $this->backend );
		try {
			return Timeline::onTagHook( $source, [], $parser );
		} finally {
			$class->setStaticPropertyValue( 'backend', null );
		}
	}

	private MemoryFileBackend $backend;

	/** @return string[] The names of the stored files */
	private function storedFiles(): array {
		$dir = $this->backend->getContainerStoragePath( 'timeline-render' );
		$files = $this->backend->getFileList( [ 'dir' => $dir ] );
		$names = $files === null ? [] : array_map( 'basename', iterator_to_array( $files ) );
		sort( $names );
		return $names;
	}

	public function testTimelineIsRenderedAndStored(): void {
		// horizontal.txt has links, so it has an image map
		$html = $this->tagHtml( file_get_contents( __DIR__ . '/../data/horizontal.txt' ) );
		$this->assertMatchesRegularExpression(
			'/<img usemap="#timeline_(\w+)" src="[^"]*\/timeline\/\1\.svg"/', $html );
		$this->assertStringContainsString( '<area href="https://example.org/b1"', $html );
		$this->assertMatchesRegularExpression( '/^\w+\.map,\w+\.svg$/', implode( ',', $this->storedFiles() ) );
	}

	public function testRenderTimeIsRecorded(): void {
		$stats = StatsFactory::newUnitTestingHelper();
		$this->setService( 'StatsFactory', $stats->getStatsFactory() );
		$this->tagHtml( file_get_contents( __DIR__ . '/../data/vertical.txt' ) );
		// An error in the timeline is a render too
		$this->tagHtml( "ImageSize = width:{{lc:MARKER}} height:100\n" );
		$this->assertSame( 2, $stats->count( 'timeline_render_seconds' ) );
		$this->assertSame( 1, $stats->count( 'timeline_error_total' ) );
	}

	public function testNoMapIsStoredWithoutLinks(): void {
		$html = $this->tagHtml( "ImageSize = width:400 height:200\nPlotArea = left:60 right:20 bottom:30 top:20\n"
			. "DateFormat = yyyy\nPeriod = from:1900 till:2000\nTimeAxis = orientation:horizontal\n"
			. "PlotData =\n  bar:A from:1900 till:2000 text:Label\n" );
		$this->assertStringContainsString( '<img src=', $html );
		$this->assertStringNotContainsString( '<map', $html );
		$this->assertMatchesRegularExpression( '/^\w+\.svg$/', implode( ',', $this->storedFiles() ) );
	}

	public function testErrorInTimelineIsShown(): void {
		$html = $this->tagHtml( "ImageSize = width:{{lc:MARKER}} height:100\n" );
		$this->assertStringContainsString( self::COMPILER_ERROR, $html );
		$this->assertStringContainsString( 'width:{{lc:MARKER}} height:100', $html );
		$this->assertSame( [], $this->storedFiles() );
	}

	public function testTooLargeTextIsNotRendered(): void {
		$html = $this->tagHtml( str_repeat( '#', 200001 ) );
		$this->assertStringContainsString( 'larger than 200,000 bytes', $html );
		$this->assertSame( [], $this->storedFiles() );
	}

	public function testRenderTimeIsLimitedForThePage(): void {
		// The timelines before this one on the page used up the time
		$html = $this->tagHtml( file_get_contents( __DIR__ . '/../data/vertical.txt' ), 10 );
		$this->assertStringContainsString( 'took more than 10 seconds', $html );
		$this->assertSame( [], $this->storedFiles() );
	}

	public function testSlowRenderIsStopped(): void {
		if ( !class_exists( ExcimerTimer::class ) ) {
			$this->markTestSkipped( 'The time limit needs the excimer extension' );
		}
		// Little time is left, and a large timeline takes longer than that. Its text is under the
		// size limit.
		$source = "ImageSize = width:1600 height:2000\nPlotArea = left:50 right:50 bottom:50 top:50\n"
			. "DateFormat = yyyy\nPeriod = from:1000 till:2000\nTimeAxis = orientation:horizontal\nPlotData =\n"
			. str_repeat( "  bar:A from:1000 till:1990 color:red text:\"a long label of the bar\"\n", 2000 );
		$html = $this->tagHtml( $source, 9.99 );
		$this->assertStringContainsString( 'took more than 10 seconds', $html );
		$this->assertSame( [], $this->storedFiles() );
	}

	public static function provideOutput(): iterable {
		yield 'SVG' => [ 'svg' ];
		yield 'map' => [ 'map' ];
	}

	/**
	 * @dataProvider provideOutput
	 */
	public function testTooLargeOutputIsNotStored( string $ext ): void {
		$svg = file_get_contents( __DIR__ . '/../data/vertical.svg' );
		$output = [ 'svg' => $svg, 'map' => '<area />' ];
		$output[$ext] .= '<!--' . str_repeat( ' ', 5 * 1024 * 1024 ) . '-->';
		$this->backend = new MemoryFileBackend( [ 'name' => 'timeline', 'wikiId' => 'test' ] );
		$class = new ReflectionClass( Timeline::class );
		$class->setStaticPropertyValue( 'backend', $this->backend );
		try {
			$class->getMethod( 'storeTimeline' )->invoke( null, $output['svg'], $output['map'],
				$this->backend->getContainerStoragePath( 'timeline-render' ) . '/file' );
			$this->fail( 'The output was stored' );
		} catch ( TimelineException $e ) {
			$this->assertSame( 'timeline-error-storage', $e->getMessage() );
		} finally {
			$class->setStaticPropertyValue( 'backend', null );
		}
		$this->assertSame( [], $this->storedFiles() );
	}
}
