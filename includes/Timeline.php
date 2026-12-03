<?php

namespace MediaWiki\Extension\Timeline;

use DOMDocument;
use ExcimerTimer;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Timeline\Render\CompileError;
use MediaWiki\Extension\Timeline\Render\Renderer;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Message\Message;
use MediaWiki\Output\StreamFile;
use MediaWiki\Parser\Hook\ParserFirstCallInitHook;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\Sanitizer;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Upload\UploadBase;
use MediaWiki\Upload\UploadFromFile;
use MediaWiki\WikiMap\WikiMap;
use Throwable;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\LockManager\NullLockManager;
use Wikimedia\RequestTimeout\TimeoutException as RequestTimeoutException;

class Timeline implements ParserFirstCallInitHook {

	/**
	 * Bump when some change requires re-rendering all timelines
	 */
	private const int CACHE_VERSION = 5;

	/** Bytes of the error report of the renderer that are shown */
	private const int MAX_ERROR_SIZE = 64 * 1024;

	/** Largest SVG or image map that is verified and stored, in bytes */
	private const int MAX_OUTPUT_SIZE = 5 * 1024 * 1024;

	/**
	 * The limits of a render: the size of the text of one timeline, and the time for all
	 * timelines of a page together. The time limit needs the excimer extension. The largest
	 * of 360 timelines of the wikis has 22 KB and takes 0.1 seconds.
	 */
	private const int MAX_SOURCE_BYTES = 200_000;
	private const int MAX_RENDER_SECONDS = 10;

	private static ?FileBackend $backend = null;

	/** @inheritDoc */
	public function onParserFirstCallInit( $parser ) {
		$parser->setHook( 'timeline', [ self::class, 'onTagHook' ] );
	}

	/**
	 * Render timeline if necessary and display to users
	 *
	 * Based on the user's input, calculate a unique hash for the requested
	 * timeline. If it already exists in the FileBackend, serve it to the
	 * user. Otherwise call renderTimeline().
	 *
	 * Specially catch any TimelineExceptions and display a nice error for
	 * users and record it in stats.
	 */
	public static function onTagHook( ?string $timelinesrc, array $args, Parser $parser ): string {
		global $wgUploadPath;

		$pOutput = $parser->getOutput();
		$pOutput->addModuleStyles( [ 'ext.timeline.styles' ] );

		$parser->addTrackingCategory( 'timeline-tracking-category' );

		// The SVG has one font, so the font attribute of the tag has no effect
		$options = [];
		if ( $timelinesrc === null ) {
			$timelinesrc = '';
		}

		// Input for cache key
		$cacheOptions = [
			'code' => $timelinesrc,
			'options' => $options,
			'ExtVersion' => self::CACHE_VERSION,
			// Bump CACHE_VERSION when a change in includes/Render/ changes the output.
		];
		$hash = \Wikimedia\base_convert( sha1( serialize( $cacheOptions ) ), 16, 36, 31 );
		$backend = self::getBackend();
		// Storage destination path (excluding file extension)
		// TODO: Implement $wgHashedUploadDirectory layout
		$pathPrefix = $backend->getContainerStoragePath( 'timeline-render' ) . "/$hash";

		$exists = $backend->fileExists( [ 'src' => "{$pathPrefix}.svg" ] );
		if ( !$exists ) {
			try {
				self::renderTimeline( $timelinesrc, $pathPrefix, $pOutput );
			} catch ( TimelineException $e ) {
				// TODO: add error tracking category
				self::recordError( $e );
				return $e->getHtml();
			}
		}

		// The links of an SVG in an <img> do not work: an image map has them
		$map = '';
		$mapContents = $backend->getFileContents( [ 'src' => "{$pathPrefix}.map" ] );
		if ( is_string( $mapContents ) && trim( $mapContents ) !== '' ) {
			try {
				$map = self::fixMap( Html::rawElement(
					'map',
					[ 'name' => "timeline_{$hash}" ],
					str_replace( ' >', ' />', $mapContents )
				) );
			} catch ( TimelineException $e ) {
				// TODO: add error tracking category
				self::recordError( $e );
				return $e->getHtml();
			}
		}

		$img = Html::element(
			'img',
			[
				'usemap' => $map === '' ? false : "#timeline_{$hash}",
				'src' => "{$wgUploadPath}/timeline/{$hash}.svg",
			]
		);
		return Html::rawElement(
			'div',
			[ 'class' => 'timeline-wrapper' ],
			$map . $img
		);
	}

	/**
	 * Render the timeline and save the SVG, and the image map if it has one, to the file
	 * backend at $pathPrefix.
	 *
	 * @throws TimelineException
	 */
	private static function renderTimeline( string $timelinesrc, string $pathPrefix, ParserOutput $pOutput ): void {
		$result = self::render( $timelinesrc, $pOutput );
		self::storeTimeline( $result['svg'], $result['map'], $pathPrefix );
	}

	/**
	 * Run the renderer, with a limit for the size of the text and for the time.
	 *
	 * @param string $timelinesrc
	 * @param ParserOutput $pOutput Keeps the time that the timelines of the page used
	 * @return array{svg:string,map:?string}
	 * @throws TimelineException
	 */
	private static function render( string $timelinesrc, ParserOutput $pOutput ): array {
		global $wgArticlePath;

		if ( strlen( $timelinesrc ) > self::MAX_SOURCE_BYTES ) {
			throw new TimelineException( 'timeline-error-size', [ Message::numParam( self::MAX_SOURCE_BYTES ) ] );
		}
		// The time limit is for all timelines of the page together, as the limit of Scribunto
		// is for all its modules. A page with many slow timelines then costs no more than one.
		$used = (float)( $pOutput->getExtensionData( 'timeline-render-seconds' ) ?? 0 );
		$left = self::MAX_RENDER_SECONDS - $used;
		if ( $left <= 0 ) {
			throw new TimelineException( 'timeline-error-time', [ Message::numParam( self::MAX_RENDER_SECONDS ) ] );
		}
		$timer = null;
		$rendering = true;
		if ( class_exists( ExcimerTimer::class ) ) {
			$timer = new ExcimerTimer();
			$timer->setInterval( $left );
			$timer->setCallback( /** @throws TimelineException */ static function () use ( &$rendering ): void {
				// An event of the timer can arrive after stop(), when the render is over: an
				// exception would then come from any code of the wiki
				if ( $rendering ) {
					// The renderer has no catch blocks, so this ends the render
					throw new TimelineException( 'timeline-error-time',
						[ Message::numParam( self::MAX_RENDER_SECONDS ) ] );
				}
			} );
			$timer->start();
		}
		$start = microtime( true );
		try {
			try {
				return Renderer::render( $timelinesrc,
					MediaWikiServices::getInstance()->getUrlUtils()->expand( $wgArticlePath ) ?? '' );
			} finally {
				// Before the catch blocks: the timer must not throw in one of them
				$rendering = false;
				$timer?->stop();
				$seconds = microtime( true ) - $start;
				$pOutput->setExtensionData( 'timeline-render-seconds', $used + $seconds );
				self::recordRender( $seconds );
			}
		} catch ( CompileError $e ) {
			self::throwRawException( $e->getMessage() );
		} catch ( TimelineException | RequestTimeoutException $e ) {
			// The time limit of the timelines, or of the request
			throw $e;
		} catch ( Throwable $e ) {
			LoggerFactory::getInstance( 'timeline' )->error(
				'Internal error of the EasyTimeline renderer: {exception}',
				[ 'exception' => $e ]
			);
			throw new TimelineException( 'timeline-error-internal', [ Message::rawParam( Html::element(
				'pre',
				[ 'lang' => 'en', 'dir' => 'ltr' ],
				Renderer::describe( $e )
			) ) ] );
		}
	}

	/**
	 * Check the SVG like an upload, and save it and the image map to the file backend.
	 *
	 * @throws TimelineException
	 */
	private static function storeTimeline( string $svg, ?string $map, string $pathPrefix ): void {
		// verifyUpload() reads the whole file, and the files are stored: do not do that for an
		// output that no real timeline has (the renderer has this limit for the SVG).
		foreach ( [ 'svg' => $svg, 'map' => $map ?? '' ] as $ext => $content ) {
			if ( strlen( $content ) > self::MAX_OUTPUT_SIZE ) {
				LoggerFactory::getInstance( 'timeline' )->info( 'Timeline output file.{ext} too large: {size} bytes',
					[ 'ext' => $ext, 'size' => strlen( $content ) ] );
				throw new TimelineException( 'timeline-error-storage' );
			}
		}

		$svgFile = MediaWikiServices::getInstance()->getTempFSFileFactory()->newTempFSFile( 'timeline_', 'svg' );
		if ( !$svgFile || file_put_contents( $svgFile->getPath(), $svg ) === false ) {
			throw new TimelineException( 'timeline-error-temp' );
		}
		$request = new FauxRequest( [], true );
		$request->setUpload( 'file', [
			'name' => 'file.svg',
			'type' => 'image/svg',
			'tmp_name' => $svgFile->getPath(),
			'size' => strlen( $svg ),
			'error' => '',
		] );

		$upload = new UploadFromFile();
		$upload->initialize(
			'file.svg',
			$request->getUpload( 'file' )
		);

		$verification = $upload->verifyUpload();

		if ( $verification['status'] !== UploadBase::OK ) {
			LoggerFactory::getInstance( 'timeline' )->info(
				"File verification svg generated by timeline failed for {user} because {result}",
				[
					'user' => RequestContext::getMain()->getUser()->getName(),
					'resultCode' => $verification['status'],
					'result' => $upload->getVerificationErrorCode( $verification['status'] ),
					'details' => $verification['details'] ?? ''
				]
			);
			throw new TimelineException( 'timeline-error-storage' );
		}

		$backend = self::getBackend();
		$backend->prepare( [ 'dir' => dirname( $pathPrefix ) ] );
		$ops = [ [ 'op' => 'create', 'content' => $svg, 'dst' => "{$pathPrefix}.svg" ] ];
		if ( $map !== null ) {
			$ops[] = [
				'op' => 'create',
				'content' => $map,
				'dst' => "{$pathPrefix}.map",
				'headers' => [ 'Content-Type' => 'text/plain; charset=utf-8' ],
			];
		}
		if ( !$backend->doQuickOperations( $ops )->isOK() ) {
			throw new TimelineException( 'timeline-error-storage' );
		}
	}

	/**
	 * Files are saved to the file backend $wgTimelineFileBackend if set. Else
	 * default to FSFileBackend named 'timeline-backend'.
	 */
	public static function getBackend(): FileBackend {
		global $wgTimelineFileBackend, $wgUploadDirectory;

		if ( $wgTimelineFileBackend ) {
			return MediaWikiServices::getInstance()->getFileBackendGroup()
				->get( $wgTimelineFileBackend );
		}

		if ( !self::$backend ) {
			self::$backend = new FSFileBackend(
				[
					'name' => 'timeline-backend',
					'wikiId' => WikiMap::getCurrentWikiId(),
					'lockManager' => new NullLockManager( [] ),
					'containerPaths' => [ 'timeline-render' => "{$wgUploadDirectory}/timeline" ],
					'fileMode' => 0777,
					'obResetFunc' => wfResetOutputBuffers( ... ),
					'streamMimeFunc' => StreamFile::contentTypeFromPath( ... ),
					'logger' => LoggerFactory::getInstance( 'timeline' ),
				]
			);
		}

		return self::$backend;
	}

	/**
	 * Show the error report of the renderer for an error in the timeline.
	 *
	 * Only the well-formed error envelope emitted by Compiler::abort()
	 * is reflected back to the requester. Anything else is
	 * logged server-side only, with a generic error surfaced to the user.
	 *
	 * @throws TimelineException
	 */
	private static function throwRawException( string $err ): never {
		// The renderer bounds its report. Do not log or process a larger one here.
		if ( strlen( $err ) > self::MAX_ERROR_SIZE ) {
			$err = mb_strcut( $err, 0, self::MAX_ERROR_SIZE ) . "\n...";
		}

		if ( !str_starts_with( $err, '<p>EasyTimeline ' ) ) {
			LoggerFactory::getInstance( 'timeline' )->warning(
				'Unexpected EasyTimeline error report',
				[ 'error' => $err ]
			);
			throw new TimelineException( 'timeline-compilererr', [ '' ] );
		}

		// Convert the error from poorly-sanitized HTML to plain text
		$err = strtr( $err, [
			'</p><p>' => "\n\n",
			'<p>' => '',
			'</p>' => '',
			'<b>' => '',
			'</b>' => '',
			'<br>' => "\n"
		] );
		$err = Sanitizer::decodeCharReferences( $err );

		// Now convert back to HTML again
		$encErr = nl2br( htmlspecialchars( $err ) );
		// A raw param: the text is HTML-escaped already, and the message must not parse it as
		// wikitext ({{...}} of the timeline would be expanded)
		$params = [ Message::rawParam( Html::rawElement(
			'div',
			[
				'class' => [ 'error', 'timeline-error' ],
				'lang' => 'en',
				'dir' => 'ltr',
			],
			$encErr
		) ) ];
		throw new TimelineException( 'timeline-compilererr', $params );
	}

	/**
	 * Do a security check on the image map HTML
	 *
	 * @throws TimelineException
	 */
	private static function fixMap( string $html ): string {
		global $wgUrlProtocols;
		// The renderer writes "&" of a link target or URL as it is, and "<" as "&lt;". A bare "&"
		// is not valid XML: escape each "&" that does not start an XML entity.
		$html = preg_replace( '/&(?!(?:amp|lt|gt|quot|apos|#[0-9]+|#x[0-9A-Fa-f]+);)/', '&amp;', $html );
		$doc = new DOMDocument( '1.0', 'UTF-8' );
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
		$status = @$doc->loadXML( $html );
		if ( !$status ) {
			throw new TimelineException( 'timeline-invalidmap' );
		}

		$map = $doc->firstChild;
		if ( strtolower( $map->nodeName ) !== 'map' ) {
			throw new TimelineException( 'timeline-invalidmap' );
		}
		/** @phan-suppress-next-line PhanUndeclaredProperty */
		$name = $map->attributes->getNamedItem( 'name' )->value;
		$res = Html::openElement( 'map', [ 'name' => $name ] );

		$allowedAttribs = [ 'shape', 'coords', 'href', 'nohref', 'alt', 'tabindex', 'title' ];
		foreach ( $map->childNodes as $node ) {
			if ( strtolower( $node->nodeName ) !== 'area' ) {
				continue;
			}
			$ok = true;
			$attributes = [];
			foreach ( $node->attributes as $name => $value ) {
				$value = $value->value;
				$lcName = strtolower( $name );
				if ( !in_array( $lcName, $allowedAttribs ) ) {
					$ok = false;
					break;
				}
				if ( $lcName == 'href' && !str_starts_with( $value, '/' ) ) {
					$ok = false;
					foreach ( $wgUrlProtocols as $protocol ) {
						if ( str_starts_with( $value, $protocol ) ) {
							$ok = true;
							break;
						}
					}
					if ( !$ok ) {
						break;
					}
				}
				$attributes[$name] = $value;
			}
			if ( !$ok ) {
				$res .= "<!-- illegal element removed -->\n";
				continue;
			}

			$res .= Html::element( 'area', $attributes );
		}
		$res .= Html::closeElement( 'map' );

		return $res;
	}

	/**
	 * Track the time of each render, which also counts the renders. The errors are in
	 * timeline_error_total.
	 */
	private static function recordRender( float $seconds ): void {
		MediaWikiServices::getInstance()->getStatsFactory()
			->getTiming( 'timeline_render_seconds' )
			->observeSeconds( $seconds );
	}

	/**
	 * Track how often each error is received in statsd
	 */
	private static function recordError( TimelineException $ex ): void {
		MediaWikiServices::getInstance()->getStatsFactory()
			->getCounter( 'timeline_error_total' )
			->setLabel( 'exception', $ex->getStatsdKey() )
			->increment();
	}
}
