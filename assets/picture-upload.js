/**
 * Picture upload with its texts filled in (Stefan 2026-12-28): «+ media library» at a picture list of a record form asks the view and
 * the origin first, then opens the media library on «Upload»; the phone page the record head's QR code leads to shows the same
 * mask with camera and gallery. Title «name - view», alt text, caption and description are composed here from the patterns the
 * server gives (PictureUpload::words) and stay editable; the server stores what is sent.
 *
 * The record editor's media button is handled by admin.js; this script steps in before it (capture) and lets it run afterwards,
 * listening to the frame admin.js announces with the event `taxmod-media-frame`.
 */
( function () {
	'use strict';

	var W = window.taxmodPictureUpload;

	if ( ! W ) {
		return;
	}

	var L = W.labels;
	var namen = {};

	function fmt( muster ) {
		var werte = Array.prototype.slice.call( arguments, 1 );

		var naechster = 0;

		// Numbered (%1$s) and plain (%s) placeholders, as sprintf reads them.
		return muster.replace( /%(?:(\d)\$)?s/g, function ( ganz, n ) {
			var wert = werte[ n ? n - 1 : naechster++ ];

			return wert === undefined ? '' : String( wert );
		} );
	}

	function escape( text ) {
		var span = document.createElement( 'span' );

		span.textContent = text;

		return span.innerHTML;
	}

	// Prüftor 29.12.: the description field showed its HTML («<a href …»). It now reads «[CC BY 4.0](https://…)» or a bare address,
	// and becomes a link only when sent (html()).
	function link( adresse, wort ) {
		return /^https?:\/\//i.test( adresse ) && wort && wort !== adresse ? '[' + wort + '](' + adresse + ')' : ( wort || adresse );
	}

	function html( text ) {
		return escape( text ).replace( /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" rel="noopener">$1</a>' )
			.replace( /(^|[\s(])(https?:\/\/[^\s<)]+)/g, '$1<a href="$2" rel="noopener">$2</a>' );
	}

	function el( tag, klasse, text ) {
		var e = document.createElement( tag );

		if ( klasse ) {
			e.className = klasse;
		}

		if ( text !== undefined ) {
			e.textContent = text;
		}

		return e;
	}

	/**
	 * The mask in `ort`: views, origin, the someone-else fields, the four texts. Returns an object that tells the texts and whether
	 * the picture is the title picture.
	 */
	function maske( ort, name, eigen ) {
		var stand  = { ansicht: null, frei: '', herkunft: 'photo', geaendert: {} };
		var felder = {};

		ort.textContent = '';

		var ansichten = el( 'div', 'taxmod-picture-row' );
		var chips     = el( 'div', 'taxmod-picture-views' );
		var frei      = el( 'input', 'taxmod-picture-free' );

		ansichten.appendChild( el( 'span', 'taxmod-picture-label', L.view ) );
		frei.type = 'text';
		frei.placeholder = L.free;
		frei.setAttribute( 'aria-label', L.free );

		W.views.forEach( function ( ansicht ) {
			var chip = el( 'button', 'button taxmod-picture-view', ansicht.word );

			chip.type = 'button';
			chip.setAttribute( 'aria-pressed', 'false' );
			chip.addEventListener( 'click', function () {
				stand.ansicht = stand.ansicht === ansicht ? null : ansicht;
				stand.frei = '';
				frei.value = '';

				if ( stand.ansicht && stand.ansicht.origin ) {
					stand.herkunft = stand.ansicht.origin;
					herkunftZeigen();
				}

				chips.querySelectorAll( '.taxmod-picture-view' ).forEach( function ( c ) {
					c.setAttribute( 'aria-pressed', c === chip && stand.ansicht ? 'true' : 'false' );
				} );
				fuellen();
			} );
			chips.appendChild( chip );
		} );

		frei.addEventListener( 'input', function () {
			stand.frei = frei.value.trim();

			if ( stand.frei !== '' ) {
				stand.ansicht = null;
				chips.querySelectorAll( '.taxmod-picture-view' ).forEach( function ( c ) {
					c.setAttribute( 'aria-pressed', 'false' );
				} );
			}

			fuellen();
		} );
		chips.appendChild( frei );
		ansichten.appendChild( chips );
		ansichten.appendChild( el( 'span', 'taxmod-picture-hint', L.titleHint ) );
		ort.appendChild( ansichten );

		var herkunft = el( 'div', 'taxmod-picture-row' );
		var wahl     = el( 'div', 'taxmod-picture-origins' );
		var gruppe   = 'taxmod-picture-origin-' + Math.random().toString( 36 ).slice( 2 );

		herkunft.appendChild( el( 'span', 'taxmod-picture-label', L.origin ) );
		Object.keys( W.origins ).forEach( function ( schluessel ) {
			var label = el( 'label', 'taxmod-picture-origin' );
			var radio = el( 'input' );

			radio.type = 'radio';
			radio.name = gruppe;
			radio.value = schluessel;
			radio.addEventListener( 'change', function () {
				stand.herkunft = schluessel;
				herkunftZeigen();
				fuellen();
			} );
			label.appendChild( radio );
			label.appendChild( document.createTextNode( ' ' + W.origins[ schluessel ] ) );
			wahl.appendChild( label );
		} );
		herkunft.appendChild( wahl );

		var fremd = el( 'div', 'taxmod-picture-foreign' );

		fremd.appendChild( el( 'span', 'taxmod-picture-hint', L.foreignHint ) );
		[ [ 'author', L.author ], [ 'licence', L.licence ], [ 'source', L.source ] ].forEach( function ( f ) {
			var zeile = el( 'label', 'taxmod-picture-field' );
			var feld  = el( 'input' );

			feld.type = f[ 0 ] === 'source' ? 'url' : 'text';
			feld.setAttribute( 'data-taxmod-picture-foreign', f[ 0 ] );
			feld.addEventListener( 'input', fuellen );
			zeile.appendChild( el( 'span', 'taxmod-picture-label', f[ 1 ] ) );
			zeile.appendChild( feld );
			fremd.appendChild( zeile );
		} );
		herkunft.appendChild( fremd );
		ort.appendChild( herkunft );

		[ [ 'title', L.title ], [ 'alt', L.alt ], [ 'caption', L.caption ], [ 'description', L.description ] ].forEach( function ( f ) {
			var zeile = el( 'label', 'taxmod-picture-field taxmod-picture-text' );
			var feld  = el( f[ 0 ] === 'description' ? 'textarea' : 'input' );

			if ( f[ 0 ] !== 'description' ) {
				feld.type = 'text';
			} else {
				feld.rows = 2;
			}

			feld.setAttribute( 'data-taxmod-picture-text', f[ 0 ] );
			// A text the person changed stays as typed; the others follow view and origin.
			feld.addEventListener( 'input', function () {
				stand.geaendert[ f[ 0 ] ] = feld.value !== '';
			} );
			zeile.appendChild( el( 'span', 'taxmod-picture-label', f[ 1 ] ) );
			zeile.appendChild( feld );
			ort.appendChild( zeile );
			felder[ f[ 0 ] ] = feld;
		} );

		function fremdWert( schluessel ) {
			var feld = fremd.querySelector( '[data-taxmod-picture-foreign="' + schluessel + '"]' );

			return feld ? feld.value.trim() : '';
		}

		function herkunftZeigen() {
			wahl.querySelectorAll( 'input' ).forEach( function ( r ) {
				r.checked = r.value === stand.herkunft;
			} );
			fremd.hidden = stand.herkunft !== 'foreign';
		}

		function fuellen() {
			var wort  = stand.ansicht ? stand.ansicht.word : stand.frei;
			var alt   = stand.ansicht ? stand.ansicht.alt : stand.frei;
			var titel = wort === '' ? name : ( name === '' ? wort : fmt( W.patterns.title, name, wort ) );
			var texte = { title: titel, alt: alt === '' ? name : ( name === '' ? alt : fmt( W.patterns.alt, name, alt ) ) };

			if ( stand.herkunft === 'foreign' ) {
				texte.caption = fmt( W.patterns.foreign, titel, fremdWert( 'author' ), fremdWert( 'licence' ) );
				texte.description = fmt( W.patterns.foreignText, fremdWert( 'author' ), fremdWert( 'licence' ), link( fremdWert( 'source' ) ) );
			} else {
				texte.caption = fmt( W.patterns.own, titel, W.kinds[ stand.herkunft ], eigen.author, eigen.site, eigen.licence );
				texte.description = fmt( W.patterns.ownText, W.kinds[ stand.herkunft ], eigen.author, eigen.site, link( eigen.licenceUrl, eigen.licence ) );
			}

			Object.keys( texte ).forEach( function ( k ) {
				if ( ! stand.geaendert[ k ] ) {
					felder[ k ].value = texte[ k ];
				}
			} );
		}

		herkunftZeigen();
		fuellen();

		// Platinen-Regel (Stefan 2026-12-22): related records the module names (bare board ↔ revision), ticked as it proposes.
		var weitere = [];

		if ( Array.isArray( eigen.also ) && eigen.also.length > 0 ) {
			var zeile = el( 'div', 'taxmod-picture-row' );
			var reihe = el( 'div', 'taxmod-picture-origins' );

			zeile.appendChild( el( 'span', 'taxmod-picture-label', L.also ) );
			eigen.also.forEach( function ( eins ) {
				var label = el( 'label' );
				var haken = el( 'input' );

				haken.type = 'checkbox';
				haken.value = String( eins.record );
				haken.checked = !! eins.checked;
				label.appendChild( haken );
				label.appendChild( document.createTextNode( ' ' + eins.label ) );
				reihe.appendChild( label );
				weitere.push( haken );
			} );
			zeile.appendChild( reihe );
			ort.appendChild( zeile );
		}

		return {
			also: function () {
				return weitere.filter( function ( h ) {
					return h.checked;
				} ).map( function ( h ) {
					return h.value;
				} );
			},
			texts: function () {
				return {
					title: felder.title.value.trim(),
					alt: felder.alt.value.trim(),
					caption: felder.caption.value.trim(),
					description: html( felder.description.value.trim() ),
				};
			},
			first: function () {
				return !! ( stand.ansicht && stand.ansicht.title );
			},
			complete: function () {
				return stand.herkunft !== 'foreign' || ( fremdWert( 'author' ) !== '' && fremdWert( 'licence' ) !== '' && fremdWert( 'source' ) !== '' );
			},
		};
	}

	function sagen( text, ton ) {
		if ( typeof window.taxmodMessage === 'function' ) {
			window.taxmodMessage( text, ton );
		}
	}

	function kontext( satz ) {
		if ( namen[ satz ] ) {
			return Promise.resolve( namen[ satz ] );
		}

		var adresse = W.ajax + '?action=' + encodeURIComponent( W.context ) + '&nonce=' + encodeURIComponent( W.nonce ) + '&record=' + encodeURIComponent( satz );

		return fetch( adresse, { credentials: 'same-origin' } ).then( function ( antwort ) {
			return antwort.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( json && json.data && json.data.message ? json.data.message : L.failed );
			}

			namen[ satz ] = json.data;

			return json.data;
		} );
	}

	// ---- PC: the record form's picture list ----

	var offen = null;

	function dialog() {
		return document.getElementById( 'taxmod-picture-dialog' );
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf  = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-media-library' ) : null;
		var liste  = knopf ? knopf.closest( '[data-taxmod-pictures]' ) : null;
		var editor = knopf ? knopf.closest( '[data-taxmod-picture-record]' ) : null;
		var schalter = dialog();

		if ( ! knopf || ! liste || ! editor || ! schalter || knopf.hasAttribute( 'data-taxmod-picture-asked' ) ) {
			return;
		}

		ereignis.preventDefault();
		ereignis.stopImmediatePropagation();

		var tafel = schalter.parentNode.querySelector( '.taxmod-picture-mask' );

		offen = { knopf: knopf, liste: liste, maske: null, satz: editor.getAttribute( 'data-taxmod-picture-record' ) };
		tafel.textContent = L.loading;
		schalter.checked = true;

		kontext( editor.getAttribute( 'data-taxmod-picture-record' ) ).then( function ( daten ) {
			offen.maske = maske( tafel, daten.name, daten );
		} ).catch( function ( fehler ) {
			tafel.textContent = fehler.message;
		} );
	}, true );

	function weiter( mitTexten ) {
		var schalter = dialog();

		if ( ! offen || ( mitTexten && ( ! offen.maske || ! offen.maske.complete() ) ) ) {
			if ( mitTexten && offen && offen.maske ) {
				sagen( L.missing, 'bad' );
			}

			return;
		}

		var knopf = offen.knopf;

		knopf.taxmodPicture = offen.maske ? { texts: mitTexten ? offen.maske.texts() : null, first: offen.maske.first(), liste: offen.liste, also: offen.maske.also(), satz: offen.satz } : null;
		schalter.checked = false;
		offen = null;
		// admin.js opens the media library as before; the frame it announces gets the texts below.
		knopf.setAttribute( 'data-taxmod-picture-asked', '1' );
		knopf.click();
		knopf.removeAttribute( 'data-taxmod-picture-asked' );
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var ziel = ereignis.target instanceof Element ? ereignis.target.closest( '[data-taxmod-picture-go]' ) : null;

		if ( ziel ) {
			ereignis.preventDefault();
			weiter( ziel.getAttribute( 'data-taxmod-picture-go' ) === 'upload' );
		}
	} );

	document.addEventListener( 'taxmod-media-frame', function ( ereignis ) {
		var knopf  = ereignis.target;
		var auftrag = knopf && knopf.taxmodPicture;
		var rahmen = ereignis.detail && ereignis.detail.frame;

		if ( ! auftrag || ! rahmen ) {
			return;
		}

		knopf.taxmodPicture = null;

		var params = {};

		params[ W.field ] = JSON.stringify( auftrag.texts );
		params[ W.nonceField ] = W.nonce;

		function setzen() {
			var fenster = rahmen.uploader;

			// «Choose from media library» keeps the texts the pictures already have.
			if ( ! auftrag.texts ) {
				return;
			}

			if ( fenster && fenster.uploader && typeof fenster.uploader.param === 'function' ) {
				Object.keys( params ).forEach( function ( k ) {
					fenster.uploader.param( k, params[ k ] );
				} );
			} else if ( fenster && fenster.options && fenster.options.uploader ) {
				fenster.options.uploader.params = Object.assign( fenster.options.uploader.params || {}, params );
			}
		}

		setzen();
		rahmen.on( 'uploader:ready', setzen );
		rahmen.on( 'open', function () {
			setzen();

			if ( rahmen.content && typeof rahmen.content.mode === 'function' ) {
				rahmen.content.mode( 'upload' );
			}
		} );

		// The ticked related records take the chosen pictures too, on the server; this record gets them through its form.
		if ( auftrag.also.length > 0 ) {
			rahmen.on( 'select', function () {
				var daten = new FormData();

				daten.append( 'action', W.hang );
				daten.append( W.nonceField, W.nonce );
				daten.append( 'record', auftrag.satz );
				daten.append( 'first', auftrag.first ? '1' : '' );
				auftrag.also.forEach( function ( id ) {
					daten.append( 'also[]', id );
				} );
				rahmen.state().get( 'selection' ).each( function ( bild ) {
					daten.append( 'media[]', bild.get( 'id' ) );
				} );
				fetch( W.ajax, { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
					return antwort.json();
				} ).then( function ( json ) {
					if ( ! json || ! json.success ) {
						throw new Error( json && json.data && json.data.message ? json.data.message : L.failed );
					}
				} ).catch( function ( fehler ) {
					sagen( fehler.message || L.failed, 'bad' );
				} );
			} );
		}

		// The oblique view is the title picture (D-1205): after admin.js added the rows, the new one moves to the first place.
		if ( auftrag.first ) {
			// admin.js adds its own `select` listener after this event, so the row is there only one turn later.
			rahmen.on( 'select', function () {
				window.setTimeout( function () {
					var zeilen = auftrag.liste.querySelectorAll( 'li.taxmod-switch-chosen' );
					var letzte = zeilen[ zeilen.length - 1 ];
					var stern  = letzte ? letzte.querySelector( '.taxmod-title-picture' ) : null;

					if ( stern && ! stern.disabled ) {
						stern.click();
					}
				}, 0 );
			} );
		}
	} );

	// ---- Phone: the page the record head's QR code opens ----

	function telefon( ort ) {
		var satz   = ort.getAttribute( 'data-taxmod-picture-record' );
		var feld   = ort.getAttribute( 'data-taxmod-picture-field' );
		var eigen  = JSON.parse( ort.getAttribute( 'data-taxmod-picture-own' ) || '{}' );
		var tafel  = el( 'div', 'taxmod-picture-mask-body' );
		var knoepfe = el( 'div', 'taxmod-picture-take' );
		var liste  = el( 'ul', 'taxmod-picture-sent' );

		ort.appendChild( tafel );
		ort.appendChild( knoepfe );
		ort.appendChild( liste );

		var m = maske( tafel, ort.getAttribute( 'data-taxmod-picture-name' ) || '', eigen );

		// Stefan 29.12. «Aus Galerie öffnet auch Kamera oder Datei»: the camera button goes straight to the camera (capture); the other
		// one asks for picture types by name, not `image/*`, so a phone offers its picture choice rather than camera or files.
		[ [ 'camera', L.camera, true, 'dashicons-camera' ], [ 'gallery', L.gallery, false, 'dashicons-format-gallery' ] ].forEach( function ( art ) {
			// D-1683: a filled blue button only on a row; both page buttons look alike, the icon tells them apart.
			var label = el( 'label', 'button taxmod-picture-big' );
			var datei = el( 'input' );

			label.appendChild( el( 'span', 'dashicons ' + art[ 3 ] ) );
			label.appendChild( document.createTextNode( ' ' + art[ 1 ] ) );
			datei.type = 'file';
			datei.hidden = true;

			if ( art[ 2 ] ) {
				datei.accept = 'image/*';
				datei.setAttribute( 'capture', 'environment' );
			} else {
				datei.accept = 'image/jpeg,image/png,image/webp,image/heic,image/heif,image/gif';
				datei.multiple = true;
			}

			datei.addEventListener( 'change', function () {
				var dateien = Array.prototype.slice.call( datei.files || [] );

				datei.value = '';
				senden( dateien );
			} );
			label.appendChild( datei );
			knoepfe.appendChild( label );

			if ( ! art[ 2 ] ) {
				knoepfe.appendChild( el( 'span', 'taxmod-picture-hint', L.galleryHint ) );
			}
		} );

		// Stefan 29.12.: the record's pictures stand below in their order — those already there and each one just added (large, with a
		// tick, «die Rückmeldung ist noch dürftig»), each with «−» and «↑ ↓» («Bilder nach oben, nach unten schieben»); the first is
		// the title picture. Every answer of the server brings the whole list back, so the page shows what the record holds.
		var frisch = {};
		var bilder = JSON.parse( ort.getAttribute( 'data-taxmod-picture-list' ) || '[]' );

		function posten( daten ) {
			daten.append( W.nonceField, W.nonce );
			daten.append( 'record', satz );
			daten.append( 'field', feld );

			return fetch( W.ajax, { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
				return antwort.json();
			} ).then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( json && json.data && json.data.message ? json.data.message : L.failed );
				}

				return json.data;
			} );
		}

		function verschieben( stelle, um ) {
			var neu   = bilder.slice();
			var ziel  = stelle + um;
			var daten = new FormData();

			if ( ziel < 0 || ziel >= neu.length ) {
				return;
			}

			neu.splice( ziel, 0, neu.splice( stelle, 1 )[ 0 ] );
			daten.append( 'action', W.order );
			neu.forEach( function ( bild ) {
				daten.append( 'media[]', bild.id );
			} );
			bilder.forEach( function ( bild ) {
				daten.append( 'shown[]', bild.id );
			} );
			liste.classList.add( 'taxmod-picture-busy' );
			posten( daten ).then( function ( antwort ) {
				zeigen( antwort.pictures, neu[ ziel ].id );
				sagen( L.moved, 'ok' );
			} ).catch( function ( fehler ) {
				sagen( fehler.message || L.failed, 'bad' );
			} ).then( function () {
				liste.classList.remove( 'taxmod-picture-busy' );
			} );
		}

		function eintrag( bild, stelle ) {
			var zeile    = el( 'li', 'taxmod-picture-done' + ( frisch[ bild.id ] ? ' is-new' : '' ) );
			var vorschau = el( 'img' );
			var text     = el( 'span', 'taxmod-picture-done-title' );
			var tasten   = el( 'span', 'taxmod-picture-done-keys' );
			var frage    = el( 'span', 'taxmod-picture-ask' );
			var ja       = el( 'button', 'button', L.remove );
			var nein     = el( 'button', 'button', L.keep );
			var taste    = function ( zeichen, wort, an ) {
				var knopf = el( 'button', 'button taxmod-picture-key', zeichen );

				knopf.type = 'button';
				knopf.title = wort;
				knopf.setAttribute( 'aria-label', wort + ': ' + bild.title );
				knopf.disabled = ! an;
				tasten.appendChild( knopf );

				return knopf;
			};

			zeile.setAttribute( 'data-taxmod-picture-media', String( bild.id ) );
			// Prüftor 29.12.: a picture whose file is missing showed an empty area; it shows a picture sign instead.
			var platzhalter = function () {
				var zeichen = el( 'span', 'taxmod-picture-done-missing dashicons dashicons-format-image' );

				zeichen.setAttribute( 'aria-hidden', 'true' );
				vorschau.replaceWith( zeichen );
			};

			vorschau.alt = '';
			vorschau.addEventListener( 'error', platzhalter );

			if ( bild.thumb ) {
				vorschau.src = bild.thumb;
			} else {
				window.setTimeout( platzhalter, 0 );
			}

			if ( frisch[ bild.id ] ) {
				text.appendChild( el( 'span', 'dashicons dashicons-yes-alt' ) );
			}

			text.appendChild( el( 'span', 'taxmod-picture-done-name', bild.title ) );

			if ( stelle === 0 ) {
				text.appendChild( el( 'span', 'taxmod-picture-done-first', L.titleImage ) );
			}

			taste( '↑', L.up, stelle > 0 ).addEventListener( 'click', function () {
				verschieben( stelle, -1 );
			} );
			taste( '↓', L.down, stelle < bilder.length - 1 ).addEventListener( 'click', function () {
				verschieben( stelle, 1 );
			} );

			var minus = taste( '−', L.remove, true );

			minus.classList.add( 'taxmod-picture-remove' );
			ja.type = nein.type = 'button';
			frage.hidden = true;
			frage.appendChild( el( 'span', '', fmt( L.removeAsk, bild.title ) ) );
			frage.appendChild( ja );
			frage.appendChild( nein );

			minus.addEventListener( 'click', function () {
				frage.hidden = false;
				tasten.hidden = true;
				nein.focus();
			} );
			nein.addEventListener( 'click', function () {
				frage.hidden = true;
				tasten.hidden = false;
			} );
			ja.addEventListener( 'click', function () {
				var daten = new FormData();

				daten.append( 'action', W.remove );
				daten.append( 'media', bild.id );
				// Off the related records only for a picture this page sent there; one that was already here leaves only this record.
				( frisch[ bild.id ] || [] ).forEach( function ( id ) {
					daten.append( 'also[]', id );
				} );
				zeile.classList.add( 'taxmod-picture-busy' );
				posten( daten ).then( function ( antwort ) {
					delete frisch[ bild.id ];
					zeigen( antwort.pictures );
					sagen( fmt( antwort.deleted ? L.removed : L.unhung, bild.title ), 'ok' );
				} ).catch( function ( fehler ) {
					zeile.classList.remove( 'taxmod-picture-busy' );
					sagen( fehler.message || L.failed, 'bad' );
				} );
			} );

			zeile.appendChild( vorschau );
			zeile.appendChild( text );
			zeile.appendChild( tasten );
			zeile.appendChild( frage );

			return zeile;
		}

		function zeigen( liste2, blick ) {
			bilder = Array.isArray( liste2 ) ? liste2 : [];
			liste.textContent = '';

			if ( bilder.length > 0 ) {
				liste.appendChild( el( 'li', 'taxmod-picture-sent-head', L.onRecord ) );
			}

			bilder.forEach( function ( bild, stelle ) {
				var zeile = eintrag( bild, stelle );

				liste.appendChild( zeile );

				if ( blick === bild.id ) {
					zeile.scrollIntoView( { block: 'nearest', behavior: 'smooth' } );
				}
			} );
		}

		zeigen( bilder );

		function senden( dateien ) {
			if ( dateien.length === 0 ) {
				return;
			}

			if ( ! m.complete() ) {
				sagen( L.missing, 'bad' );

				return;
			}

			var texte = m.texts();
			var erste = m.first();

			ort.classList.add( 'taxmod-picture-busy' );
			sagen( L.sending, 'info' );

			dateien.reduce( function ( kette, datei, stelle ) {
				return kette.then( function () {
					var daten = new FormData();

					daten.append( 'action', W.upload );
					daten.append( W.nonceField, W.nonce );
					daten.append( W.field, JSON.stringify( texte ) );
					daten.append( 'record', satz );
					daten.append( 'field', feld );
					// Of several files only the first can stand first.
					daten.append( 'first', erste && stelle === 0 ? '1' : '' );
					daten.append( 'file', datei );
					m.also().forEach( function ( id ) {
						daten.append( 'also[]', id );
					} );

					return fetch( W.ajax, { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
						return antwort.json();
					} ).then( function ( json ) {
						if ( ! json || ! json.success ) {
							throw new Error( json && json.data && json.data.message ? json.data.message : L.failed );
						}

						frisch[ json.data.id ] = json.data.also || [];
						zeigen( json.data.pictures, json.data.id );
						sagen( fmt( L.sent, json.data.title ), 'ok' );
					} );
				} );
			}, Promise.resolve() ).catch( function ( fehler ) {
				sagen( fehler.message || L.failed, 'bad' );
			} ).then( function () {
				ort.classList.remove( 'taxmod-picture-busy' );
			} );
		}
	}

	function start() {
		document.querySelectorAll( '.taxmod-picture-phone' ).forEach( telefon );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
