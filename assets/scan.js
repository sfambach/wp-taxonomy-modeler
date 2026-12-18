/**
 * «Scannbar» (Stefan 2026-12-18): the camera button beside an input a code may be scanned into ({@see ScanButton}). A click
 * opens the camera; the first code read lands in the input as if typed — `input` and `change` fire — so the page goes on as with
 * the hand scanner (a scanner is a keyboard, D-1206). A search box and the scanner page send their form at once, as Enter would.
 *
 * ```mermaid
 * flowchart LR
 *   B[📷 click] --> C{camera?}
 *   C -- no --> M[message, nothing filled]
 *   C -- yes --> D{"native BarcodeDetector?"}
 *   D -- yes --> R[read frames]
 *   D -- no --> Z["ZXing (assets/vendor/barcode-detector, wasm loaded once)"] --> R
 *   R --> K{"fits the kind?"} -- yes --> F[fill input, close]
 *   K -- no --> R
 * ```
 *
 * ⚠️ *Never a dialog in a dialog (guide §5): a button inside an open dialog shows the camera in that dialog, under its field.*
 * ⚠️ *The buttons are drawn invisible; this script shows them only where a camera can be asked for (HTTPS and `mediaDevices`).*
 */
( function () {
	'use strict';

	var config = window.taxmodScan || {};
	var words  = config.words || { title: 'Scan', cancel: 'Cancel', noCamera: 'No camera available.', wrong: 'Not a code for this field: %s' };
	var FORMATS = [ 'qr_code', 'data_matrix', 'code_128', 'code_39', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf' ];
	var detectorPromise = null;

	if ( ! window.isSecureContext || ! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia ) {
		return;
	}

	document.documentElement.classList.add( 'taxmod-can-scan' );

	function element( tag, className, text ) {
		var node = document.createElement( tag );
		node.className = className;

		if ( text !== undefined ) {
			node.textContent = text;
		}

		return node;
	}

	function say( text ) {
		if ( typeof window.taxmodMessage === 'function' ) {
			window.taxmodMessage( text, 'bad' );
		} else {
			window.console.warn( text );
		}
	}

	/** The native detector where the browser has one with our formats, else the ZXing ponyfill, loaded on first use. */
	function detector() {
		if ( detectorPromise ) {
			return detectorPromise;
		}

		detectorPromise = ( 'BarcodeDetector' in window
			? window.BarcodeDetector.getSupportedFormats().catch( function () {
				return [];
			} )
			: Promise.resolve( [] )
		).then( function ( native ) {
			var formats = FORMATS.filter( function ( format ) {
				return native.indexOf( format ) !== -1;
			} );

			if ( formats.length > 0 ) {
				return new window.BarcodeDetector( { formats: formats } );
			}

			return loadFallback().then( function ( api ) {
				return new api.BarcodeDetector( { formats: FORMATS } );
			} );
		} );
		detectorPromise.catch( function () {
			detectorPromise = null;
		} );

		return detectorPromise;
	}

	function loadFallback() {
		if ( window.BarcodeDetectionAPI ) {
			return Promise.resolve( window.BarcodeDetectionAPI );
		}

		return new Promise( function ( resolve, reject ) {
			var script = document.createElement( 'script' );
			script.src = config.fallback;
			script.onload = function () {
				var api = window.BarcodeDetectionAPI;

				if ( ! api ) {
					reject( new Error( 'ZXing did not load' ) );
					return;
				}

				// The wasm comes from this plugin, never from a CDN.
				api.prepareZXingModule( {
					overrides: {
						locateFile: function ( path, prefix ) {
							return path.slice( -5 ) === '.wasm' ? config.wasm : prefix + path;
						},
					},
				} );
				resolve( api );
			};
			script.onerror = reject;
			document.head.appendChild( script );
		} );
	}

	/** GS1 check digit (as ScannedCode::isGtin): 8, 12, 13 or 14 digits. */
	function isGtin( digits ) {
		if ( ! /^\d+$/.test( digits ) || [ 8, 12, 13, 14 ].indexOf( digits.length ) === -1 ) {
			return false;
		}

		var sum = 0;

		for ( var i = digits.length - 2, weight = 3; i >= 0; i--, weight = weight === 3 ? 1 : 3 ) {
			sum += Number( digits[ i ] ) * weight;
		}

		return ( 10 - ( sum % 10 ) ) % 10 === Number( digits[ digits.length - 1 ] );
	}

	/** What the field takes of a read code, or null when the code is not one for it. */
	function fitting( kind, raw ) {
		// *A distributor's DataMatrix (ISO 15434) parts its fields with GS/RS: kept as «|», so the server's ScanEngine can still read them.*
		var code = String( raw || '' ).replace( /[\x1D\x1E]/g, '|' ).replace( /[\x00-\x1F\x7F]/g, '' ).replace( /\|+$/, '' ).trim();

		if ( code === '' ) {
			return null;
		}

		if ( kind === 'gtin' ) {
			return isGtin( code ) ? code : null;
		}

		if ( kind === 'label' ) {
			var link = code.match( /[?&]taxmod_open_record=(\d{1,18})(?:&|#|$)/ );

			if ( link ) {
				return link[ 1 ];
			}

			var label = code.match( /^([A-Za-z])\s*[^A-Za-z0-9\s]?\s*(\d{1,18})$/ );
			var letters = config.letters || [];

			return label && letters.indexOf( label[ 1 ].toUpperCase() ) !== -1 ? label[ 1 ].toUpperCase() + '-' + label[ 2 ] : null;
		}

		return code;
	}

	function fill( input, value, submit ) {
		input.value = value;
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		input.focus();

		if ( submit && input.form ) {
			input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
		}
	}

	/** The camera view: in its own dialog, or under the field when the button stands in an open dialog. */
	function view( button, onCancel ) {
		var inside = button.closest( '.taxmod-dialog-panel, .taxmod-dialog' );
		var video  = element( 'video', 'taxmod-scan-video' );
		video.setAttribute( 'playsinline', '' );
		video.muted = true;

		var cancel = element( 'button', 'button taxmod-dialog-cancel', words.cancel );
		cancel.type = 'button';
		cancel.addEventListener( 'click', onCancel );

		if ( inside ) {
			var box = element( 'span', 'taxmod-scan-inline' );
			box.appendChild( video );
			box.appendChild( cancel );
			button.closest( '.taxmod-scan-field' ).after( box );

			return { video: video, remove: function () {
				box.remove();
			} };
		}

		var shell  = element( 'span', 'taxmod-chooser taxmod-scan' );
		var toggle = document.createElement( 'input' );
		toggle.type = 'checkbox';
		toggle.className = 'taxmod-dialog-switch';
		toggle.checked = true;

		var dialog = element( 'span', 'taxmod-dialog' );
		var panel  = element( 'span', 'taxmod-dialog-panel' );
		var head   = element( 'span', 'taxmod-dialog-head' );
		var close  = element( 'button', 'taxmod-dialog-close taxmod-dialog-cancel', '×' );
		var title  = element( 'span', 'taxmod-dialog-title', words.title );
		var body   = element( 'span', 'taxmod-dialog-body' );
		var foot   = element( 'span', 'taxmod-dialog-foot' );

		close.type  = 'button';
		close.title = words.cancel;
		close.addEventListener( 'click', onCancel );
		title.setAttribute( 'role', 'heading' );
		title.setAttribute( 'aria-level', '2' );
		head.appendChild( title );
		head.appendChild( close );
		body.appendChild( video );
		foot.appendChild( cancel );
		panel.appendChild( head );
		panel.appendChild( body );
		panel.appendChild( foot );
		dialog.appendChild( element( 'span', 'taxmod-dialog-shade' ) );
		dialog.appendChild( panel );
		shell.appendChild( toggle );
		shell.appendChild( dialog );
		document.body.appendChild( shell );
		cancel.focus();

		return { video: video, remove: function () {
			shell.remove();
		} };
	}

	function scan( button, done ) {
		var input = document.getElementById( button.getAttribute( 'data-taxmod-scan-for' ) || '' );
		var kind  = button.getAttribute( 'data-taxmod-scan' ) || 'text';
		var stream = null;
		var ended = false;
		var lastWrong = '';
		var shown;

		if ( ! input ) {
			done();
			return;
		}

		function end() {
			ended = true;

			if ( stream ) {
				stream.getTracks().forEach( function ( track ) {
					track.stop();
				} );
			}

			shown.remove();
			done();
		}

		shown = view( button, end );

		Promise.all( [
			navigator.mediaDevices.getUserMedia( { video: { facingMode: { ideal: 'environment' } }, audio: false } ),
			detector(),
		] ).then( function ( parts ) {
			stream = parts[ 0 ];

			if ( ended ) {
				end();
				return;
			}

			shown.video.srcObject = stream;

			return shown.video.play().then( function () {
				read( parts[ 1 ] );
			} );
		} ).catch( function ( error ) {
			if ( ! ended ) {
				say( words.noCamera + ( error && error.message ? ' (' + error.message + ')' : '' ) );
				end();
			}
		} );

		function read( reader ) {
			if ( ended ) {
				return;
			}

			reader.detect( shown.video ).then( function ( codes ) {
				for ( var i = 0; i < codes.length; i++ ) {
					var value = fitting( kind, codes[ i ].rawValue );

					if ( value !== null ) {
						end();
						fill( input, value, button.hasAttribute( 'data-taxmod-scan-submit' ) );
						return;
					}

					if ( codes[ i ].rawValue !== lastWrong ) {
						lastWrong = codes[ i ].rawValue;
						say( words.wrong.replace( '%s', lastWrong ) );
					}
				}

				window.setTimeout( function () {
					read( reader );
				}, 150 );
			} ).catch( function () {
				window.setTimeout( function () {
					read( reader );
				}, 300 );
			} );
		}
	}

	document.addEventListener( 'taxmod:action', function ( event ) {
		if ( ! event.detail || event.detail.action !== 'taxmod-scan' ) {
			return;
		}

		scan( event.detail.button, event.detail.done );
	} );

	// For checks and the other scripts: the reading rule of a code for a kind, without a camera.
	window.taxmodScanFits = fitting;
}() );
