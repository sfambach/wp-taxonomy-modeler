/**
 * Beiträge und Links als Link-Liste (Stefan 14./15.12.2026: «im Grunde ist Beiträge ein Link … Eingabe im Dialog, Anzeige als Link,
 * + und Müll für Neues und Löschen», «auch wäre eine Suche der Beiträge nett im Dialog»).
 *
 * Gilt für jede Tabelle im Formular eines Satzes, deren Zeilen eine Adresse mit Beschriftung tragen (die Zeile hat Mediathek- und
 * Linkknopf mit `data-taxmod-caption`, D-856). Die Tabelle bleibt im Formular und schickt ihre Felder wie bisher; sie wird nur
 * verborgen. Davor steht je Zeile ein Link mit den übrigen Werten als Chips, ✎ und dem Mülleimer der Zeile. Eine Zeile ohne Adresse
 * bleibt mit ihren Feldern in der Tabelle stehen (Stefan 25.12.2026); gibt es keine, steht das «+» der letzten Zeile darunter. Gilt in
 * jedem Formular, auch auf den Seiten der Logistik-Module. ✎ legt die Felder der Zeile in einen Dialog — dort auch die
 * Suche in den eigenen Beiträgen über die Suche des WordPress-Linkdialogs (D-1413: Entwürfe, nur im Titel). «Abbrechen» stellt die
 * alten Werte her. Ohne Skript bleibt die Tabelle.
 */
( function () {
	'use strict';

	var worte  = window.taxmodLinkListWords || {};

	function wort( schluessel, ersatz ) {
		return worte[ schluessel ] || ersatz;
	}

	// *The post search of WordPress answers titles as HTML («Retro Projekt &#8211; …»); a field takes the plain text (F28).*
	function klartext( html ) {
		return new DOMParser().parseFromString( '<!doctype html><body>' + ( html || '' ), 'text/html' ).body.textContent;
	}

	function feld( name ) {
		return name ? document.querySelector( '[name="' + name.replace( /"/g, '\\"' ) + '"]' ) : null;
	}

	function knopf( symbol, titel, klasse ) {
		var b = document.createElement( 'button' );

		b.type      = 'button';
		b.className = 'button taxmod-icon-button ' + ( klasse || '' );
		b.title     = titel;
		b.setAttribute( 'aria-label', titel );
		b.innerHTML = '<span class="dashicons dashicons-' + symbol + '" aria-hidden="true"></span>';

		return b;
	}

	// *Die Linkknöpfe stehen bei einer Adresse mit Beschriftung in der Aktionsspalte (D-856), sonst neben der Adresse in ihrer Zelle
	// (Quellen einer Revision, Stefan 25.12.2026). Hat die Zeile mehrere Adressen (Webseite, Datei), ist die erste gefüllte der Link
	// (Stefan 28.12.2026: Quellen mit leerer Webseite und gefüllter Datei blieben als breite Eingabezeilen stehen); leer ist die Zeile
	// erst, wenn alle leer sind.*
	function linkZeile( zeile ) {
		var acts   = zeile.querySelector( 'td.taxmod-table-acts' );
		var medien = zeile.querySelector( 'td.taxmod-table-acts .taxmod-media-wplink[data-taxmod-caption]' );
		var alle   = [];

		if ( ! acts ) {
			return null;
		}

		if ( medien ) {
			alle = [ feld( medien.getAttribute( 'data-taxmod-address' ) ) ];
		} else {
			zeile.querySelectorAll( 'td.taxmod-table-cell .taxmod-media-wplink[data-taxmod-address]' ).forEach( function ( m ) {
				var f = feld( m.getAttribute( 'data-taxmod-address' ) );

				if ( f && alle.indexOf( f ) === -1 ) {
					alle.push( f );
				}

				medien = medien || m;
			} );
		}

		alle = alle.filter( Boolean );

		if ( ! medien || alle.length === 0 ) {
			return null;
		}

		var gefuellt = alle.filter( function ( f ) {
			return f.value.trim() !== '';
		} );

		return {
			zeile:   zeile,
			adresse: gefuellt[ 0 ] || alle[ 0 ],
			alle:    alle,
			titel:   feld( medien.getAttribute( 'data-taxmod-caption' ) || '' ),
			acts:    acts,
		};
	}

	function istLeer( e ) {
		return e.alle.every( function ( f ) {
			return f.value.trim() === '';
		} );
	}

	// *Was eine Zelle zeigt: gewählte Einträge, Werte der Eingaben, das Wort eines gewählten Satzes.*
	// *Gewählte Einträge (Kategorie) stehen vor dem Link, alles andere als Chip dahinter (Stefan 28.12.2026: «Gerber: Link»).*
	function werteDer( zelle, ausser, vorn ) {
		var werte = [];

		zelle.querySelectorAll( 'select' ).forEach( function ( wahl ) {
			Array.prototype.forEach.call( wahl.selectedOptions, function ( option ) {
				if ( option.value !== '' && option.textContent.trim() !== '' ) {
					vorn.push( option.textContent.trim() );
				}
			} );
		} );
		// *Eine weitere Datei oder Adresse zeigt ihr Wort, nicht die lange Adresse.*
		var gezeichnet = zelle.querySelector( 'a.taxmod-media' );

		if ( gezeichnet && gezeichnet.textContent.trim() !== '' ) {
			werte.push( gezeichnet.textContent.trim() );
		}

		zelle.querySelectorAll( 'input' ).forEach( function ( eingabe ) {
			if ( ausser.indexOf( eingabe ) !== -1 || eingabe.hidden || /^(hidden|radio|checkbox|button|submit|search)$/.test( eingabe.type )
				|| ( gezeichnet && eingabe.type !== 'date' && eingabe.type !== 'datetime-local' && eingabe.type !== 'number' ) ) {
				return;
			}

			if ( eingabe.value.trim() === '' ) {
				return;
			}

			// *Ein Datum so, wie man es liest.*
			if ( eingabe.type === 'date' || eingabe.type === 'datetime-local' ) {
				var tag = new Date( eingabe.value );

				werte.push( isNaN( tag.getTime() ) ? eingabe.value.trim() : tag.toLocaleDateString() );

				return;
			}

			werte.push( eingabe.value.trim() );
		} );
		zelle.querySelectorAll( '.taxmod-record-word:not([hidden])' ).forEach( function ( w ) {
			if ( w.textContent.trim() !== '' ) {
				werte.push( w.textContent.trim() );
			}
		} );

		return werte;
	}

	function zeichneEintrag( eintrag, e ) {
		// *Nach dem Dialog kann eine andere Adresse gefüllt sein.*
		e.adresse = e.alle.filter( function ( f ) {
			return f.value.trim() !== '';
		} )[ 0 ] || e.adresse;

		var adresse = e.adresse ? e.adresse.value.trim() : '';
		var titel   = e.titel ? e.titel.value.trim() : '';
		var gezogen = e.acts.querySelector( 'a.taxmod-media' ) || ( e.adresse && e.adresse.closest( 'td' ) ? e.adresse.closest( 'td' ).querySelector( 'a.taxmod-media' ) : null );
		var text    = titel || ( gezogen && gezogen.textContent.trim() ) || adresse || wort( 'empty', 'New link' );
		var ziel    = /^https?:\/\//i.test( adresse ) ? adresse : ( gezogen ? gezogen.getAttribute( 'href' ) : '' );
		var inhalt  = eintrag.querySelector( '.taxmod-link-list-text' );

		inhalt.textContent = '';

		var link = document.createElement( ziel ? 'a' : 'span' );
		var vorn = [];
		var chips = [];

		link.className   = 'taxmod-link-list-link';
		link.textContent = text;

		if ( ziel ) {
			link.href   = ziel;
			link.target = '_blank';
			link.rel    = 'noopener';
		}

		Array.prototype.forEach.call( e.zeile.cells, function ( zelle ) {
			if ( zelle.classList.contains( 'taxmod-table-acts' ) || zelle.contains( e.adresse ) || zelle.contains( e.titel ) ) {
				return;
			}

			chips = chips.concat( werteDer( zelle, e.alle.concat( [ e.titel ] ), vorn ) );
		} );

		if ( vorn.length > 0 ) {
			var art = document.createElement( 'span' );

			art.className   = 'taxmod-link-list-kind';
			art.textContent = vorn.join( ', ' ) + ':';
			inhalt.appendChild( art );
		}

		inhalt.appendChild( link );

		chips.forEach( function ( w ) {
			var chip = document.createElement( 'span' );

			chip.className   = 'taxmod-link-list-chip';
			chip.textContent = w;
			inhalt.appendChild( chip );
		} );
	}

	// ---------------------------------------------------------------- Dialog

	var offen = null;

	function suche( eingabe, treffer, e ) {
		var nonce = document.getElementById( '_ajax_linking_nonce' );
		var url   = window.ajaxurl || '';
		var lauf  = 0;
		var uhr   = null;

		if ( ! nonce || ! url ) {
			eingabe.closest( '.taxmod-link-dialog-row' ).hidden = true;

			return;
		}

		eingabe.addEventListener( 'input', function () {
			clearTimeout( uhr );
			uhr = setTimeout( function () {
				var wortSuche = eingabe.value.trim();
				var mein      = ++lauf;

				if ( wortSuche.length < 2 ) {
					treffer.textContent = '';
					treffer.hidden      = true;

					return;
				}

				var daten = new URLSearchParams( { action: 'wp-link-ajax', page: '1', search: wortSuche, _ajax_linking_nonce: nonce.value, taxmod_link: '1' } );

				fetch( url, { method: 'POST', credentials: 'same-origin', body: daten } ).then( function ( antwort ) {
					return antwort.ok ? antwort.json() : [];
				} ).catch( function () {
					return [];
				} ).then( function ( liste ) {
					if ( mein !== lauf ) {
						return;
					}

					treffer.textContent = '';

					if ( ! Array.isArray( liste ) || liste.length === 0 ) {
						var leer = document.createElement( 'li' );

						leer.className   = 'taxmod-link-dialog-none';
						leer.textContent = wort( 'none', 'Nothing found' );
						treffer.appendChild( leer );
					} else {
						liste.forEach( function ( t ) {
							var li = document.createElement( 'li' );
							var b  = document.createElement( 'button' );

							b.type      = 'button';
							b.className = 'taxmod-link-dialog-hit';
							b.textContent = klartext( t.title ) || t.permalink;

							if ( t.info ) {
								var info = document.createElement( 'span' );

								info.className   = 'taxmod-link-dialog-info';
								info.textContent = klartext( t.info );
								b.appendChild( info );
							}

							b.addEventListener( 'click', function () {
								if ( e.adresse ) {
									e.adresse.value = t.permalink || '';
									e.adresse.dispatchEvent( new Event( 'change', { bubbles: true } ) );
								}

								if ( e.titel && e.titel.value.trim() === '' && t.title ) {
									e.titel.value = klartext( t.title );
									e.titel.dispatchEvent( new Event( 'change', { bubbles: true } ) );
								}

								treffer.textContent = '';
								treffer.hidden      = true;
								eingabe.value       = '';
							} );
							li.appendChild( b );
							treffer.appendChild( li );
						} );
					}

					treffer.hidden = false;
				} );
			}, 300 );
		} );
	}

	function felderIn( wurzel ) {
		return Array.prototype.slice.call( wurzel.querySelectorAll( 'input, select, textarea' ) ).filter( function ( f ) {
			return ! /^(button|submit)$/.test( f.type );
		} );
	}

	function merken( felder ) {
		return felder.map( function ( f ) {
			if ( f.tagName === 'SELECT' ) {
				return Array.prototype.map.call( f.options, function ( o ) {
					return o.selected;
				} );
			}

			return /^(radio|checkbox)$/.test( f.type ) ? f.checked : f.value;
		} );
	}

	function zuruecksetzen( felder, alt ) {
		felder.forEach( function ( f, i ) {
			if ( f.tagName === 'SELECT' ) {
				Array.prototype.forEach.call( f.options, function ( o, j ) {
					o.selected = alt[ i ][ j ];
				} );
			} else if ( /^(radio|checkbox)$/.test( f.type ) ) {
				f.checked = alt[ i ];
			} else {
				f.value = alt[ i ];
			}

			f.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}

	function oeffnen( e, eintrag, koepfe ) {
		if ( offen ) {
			return;
		}

		// *Das Formular vor dem Umzug lesen: im noch nicht eingehängten Dialog hat ein Feld keines.*
		var form   = e.adresse ? e.adresse.form : null;
		var huelle = document.createElement( 'div' );
		var kasten = document.createElement( 'div' );
		var kopf   = document.createElement( 'h2' );
		var zurueck = [];

		huelle.className = 'taxmod-link-dialog-wrap';
		kasten.className = 'taxmod-link-dialog';
		kasten.setAttribute( 'role', 'dialog' );
		kasten.setAttribute( 'aria-modal', 'true' );
		kopf.className   = 'taxmod-link-dialog-title';
		kopf.textContent = e.adresse && e.adresse.value.trim() !== '' ? wort( 'edit', 'Edit link' ) : wort( 'add', 'Add link' );
		kasten.appendChild( kopf );

		var zeileFuer = function ( beschriftung ) {
			var reihe = document.createElement( 'div' );
			var name  = document.createElement( 'span' );
			var wert  = document.createElement( 'span' );

			reihe.className = 'taxmod-link-dialog-row';
			name.className  = 'taxmod-link-dialog-label';
			wert.className  = 'taxmod-link-dialog-field';
			// *Der Kopf der Spalte samt seinem «?» (D-662) — als Kopie, die Tabelle behält ihren.*
			if ( beschriftung instanceof Element ) {
				Array.prototype.forEach.call( beschriftung.childNodes, function ( teil ) {
					name.appendChild( teil.cloneNode( true ) );
				} );
			} else {
				name.textContent = beschriftung;
			}
			reihe.appendChild( name );
			reihe.appendChild( wert );
			kasten.appendChild( reihe );

			return wert;
		};

		// *Die Suche in den Beiträgen zuerst: ein Treffer füllt Adresse und, wenn leer, Beschriftung.*
		var suchFeld = zeileFuer( wort( 'search', 'Find post' ) );
		var suchEin  = document.createElement( 'input' );
		var treffer  = document.createElement( 'ul' );

		suchEin.type        = 'search';
		suchEin.className   = 'taxmod-link-dialog-search';
		suchEin.placeholder = wort( 'searchHint', 'Title of a post or page …' );
		suchEin.setAttribute( 'aria-label', wort( 'search', 'Find post' ) );
		treffer.className   = 'taxmod-link-dialog-hits';
		treffer.hidden      = true;
		suchFeld.appendChild( suchEin );
		suchFeld.appendChild( treffer );
		suche( suchEin, treffer, e );

		// *Die Zellen der Zeile wandern in den Dialog und beim Schliessen zurück — so schicken sie wie bisher mit dem Formular.*
		var zellen = Array.prototype.filter.call( e.zeile.cells, function ( z ) {
			return ! z.classList.contains( 'taxmod-table-acts' ) && ! z.classList.contains( 'taxmod-table-lead' );
		} );
		var felder = [];

		zellen.forEach( function ( zelle ) {
			var ziel = zeileFuer( koepfe[ zelle.cellIndex ] || '' );

			while ( zelle.firstChild ) {
				zurueck.push( [ zelle, zelle.firstChild ] );
				ziel.appendChild( zelle.firstChild );
			}

			// *Mediathek und WordPress-Linkdialog stehen neben der Adresse.*
			if ( zelle.contains( e.adresse ) || ziel.contains( e.adresse ) ) {
				e.acts.querySelectorAll( '.taxmod-media-library, .taxmod-media-wplink' ).forEach( function ( m ) {
					var halter = m.parentElement && m.parentElement !== e.acts && m.parentElement.children.length === 1 ? m.parentElement : m;

					zurueck.push( [ halter.parentElement, halter, halter.nextSibling ] );
					ziel.appendChild( halter );
				} );
			}

			felder = felder.concat( felderIn( ziel ) );
		} );

		var alt   = merken( felder );
		// *War das Formular vorher unverändert, ist es nach «Abbrechen» wieder unverändert — «Speichern» wird grau (save-state.js).*
		var schonGeaendert = ! form || !! document.querySelector( '.taxmod-save.taxmod-save-changed[form="' + form.getAttribute( 'id' ) + '"]' )
			|| !! form.querySelector( '.taxmod-save.taxmod-save-changed' );
		var fuss  = document.createElement( 'div' );
		var abbr  = document.createElement( 'button' );
		var ok    = document.createElement( 'button' );

		fuss.className   = 'taxmod-link-dialog-foot';
		abbr.type        = 'button';
		abbr.className   = 'button';
		abbr.textContent = wort( 'cancel', 'Cancel' );
		ok.type          = 'button';
		ok.className     = 'button button-primary';
		ok.textContent   = wort( 'apply', 'Apply' );
		fuss.appendChild( abbr );
		fuss.appendChild( ok );
		kasten.appendChild( fuss );
		huelle.appendChild( kasten );
		document.body.appendChild( huelle );

		var schliessen = function ( behalten ) {
			if ( ! behalten ) {
				zuruecksetzen( felder, alt );

				if ( ! schonGeaendert ) {
					document.dispatchEvent( new CustomEvent( 'taxmod:saved', { detail: { form: form } } ) );
				}
			}

			zurueck.forEach( function ( z ) {
				if ( z.length === 3 ) {
					z[ 0 ].insertBefore( z[ 1 ], z[ 2 ] && z[ 2 ].parentNode === z[ 0 ] ? z[ 2 ] : null );
				} else {
					z[ 0 ].appendChild( z[ 1 ] );
				}
			} );
			huelle.remove();
			document.removeEventListener( 'keydown', taste, true );
			offen = null;
			zeichneEintrag( eintrag, e );
			eintrag.querySelector( '.taxmod-link-list-edit' ).focus();
		};
		var taste = function ( ereignis ) {
			// *Escape schliesst nur, wenn kein Dialog von WordPress (Mediathek, Linkdialog) darüber offen ist.*
			if ( ereignis.key === 'Escape' && ! document.querySelector( '#wp-link-wrap[style*="block"], .media-modal:not([style*="none"])' ) ) {
				ereignis.preventDefault();
				schliessen( false );
			}
		};

		abbr.addEventListener( 'click', function () {
			schliessen( false );
		} );
		ok.addEventListener( 'click', function () {
			schliessen( true );
		} );
		document.addEventListener( 'keydown', taste, true );
		offen = huelle;
		( e.adresse && e.adresse.value.trim() === '' ? suchEin : ( felder[ 0 ] || suchEin ) ).focus();
	}

	// ---------------------------------------------------------------- Aufbau

	function herrichten( tabelle ) {
		if ( tabelle.hasAttribute( 'data-taxmod-link-list' ) || ! tabelle.tBodies[ 0 ] ) {
			return;
		}

		var zeilen = Array.prototype.map.call( tabelle.tBodies[ 0 ].rows, linkZeile );

		if ( zeilen.length === 0 || zeilen.some( function ( z ) {
			return z === null || ! z.adresse;
		} ) ) {
			return;
		}

		var koepfe = tabelle.tHead ? Array.prototype.slice.call( tabelle.tHead.rows[ 0 ].cells ) : [];
		var liste  = document.createElement( 'ul' );
		var neu    = null;
		// Stefan 25.12.2026 (Karte 21:53): «einfach nur eine einfache Zeile, wenn der angelegt ist … Edit, um es zu bearbeiten. Oder eine
		// Zeile mit den Feldern, um was Neues hinzuzufügen» — a row without an address stays in the table with its fields.
		var offeneZeilen = zeilen.filter( istLeer );

		tabelle.setAttribute( 'data-taxmod-link-list', '' );
		tabelle.classList.toggle( 'taxmod-link-list-has-new', offeneZeilen.length > 0 );
		liste.className = 'taxmod-link-list';

		zeilen.forEach( function ( e, i ) {
			var plus = e.acts.querySelector( 'button[value="insert_part"]' );

			if ( offeneZeilen.indexOf( e ) !== -1 ) {
				return;
			}

			var eintrag = document.createElement( 'li' );
			var symbol  = document.createElement( 'span' );
			var text    = document.createElement( 'span' );
			var aendern = knopf( 'edit', wort( 'edit', 'Edit link' ), 'taxmod-link-list-edit' );
			// *Ein verknüpfter Satz (Quellen einer Revision) wird aus der Liste gelöst, nicht gelöscht (Gesamttest 1.9.2).*
			var muell   = e.acts.querySelector( 'button[value="remove_part"], button[value="unlink_part"]' );

			e.zeile.classList.add( 'taxmod-link-list-done' );
			eintrag.className = 'taxmod-link-list-item';
			symbol.className  = 'dashicons dashicons-admin-links taxmod-link-list-icon';
			symbol.setAttribute( 'aria-hidden', 'true' );
			text.className    = 'taxmod-link-list-text';
			eintrag.appendChild( symbol );
			eintrag.appendChild( text );
			eintrag.appendChild( aendern );

			// *Der Mülleimer der Zeile selbst: er schickt wie bisher «Zeile entfernen» mit dem Formular.*
			if ( muell ) {
				eintrag.appendChild( muell );
			}

			if ( plus && i === zeilen.length - 1 && offeneZeilen.length === 0 ) {
				neu = plus;
			} else if ( plus ) {
				plus.hidden = true;
			}

			aendern.addEventListener( 'click', function () {
				oeffnen( e, eintrag, koepfe );
			} );
			zeichneEintrag( eintrag, e );
			liste.appendChild( eintrag );
		} );

		if ( liste.children.length > 0 ) {
			tabelle.parentNode.insertBefore( liste, tabelle );
		}

		// *Ohne leere Zeile: das «+» der letzten Zeile unter die Liste; nach dem Neuladen steht die neue Zeile mit ihren Feldern da.*
		if ( neu ) {
			var unten = document.createElement( 'div' );

			unten.className = 'taxmod-link-list-add';
			neu.title       = wort( 'add', 'Add link' );
			unten.appendChild( neu );
			tabelle.parentNode.insertBefore( unten, tabelle.nextSibling );
		}
	}

	function alle() {
		// Stefan 25.12.2026: also on the logistics modules' pages, which have no record editor around their forms.
		// Gesamttest 1.9.2: in the record editor the form stands apart (form="…" on the fields); the table sits in its block.
		document.querySelectorAll( 'form table.taxmod-table-horizontal, table.taxmod-table-horizontal[form], .taxmod-form-field table.taxmod-table-horizontal, .taxmod-record-editor .taxmod-complex-block > table.taxmod-table-horizontal' ).forEach( herrichten );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', alle );
	} else {
		alle();
	}

	// F28 (Stefan 17.12.2026: «nach Speichern wieder 3 Felder»): a part brought up to date in place (assets/live.js) comes as a fresh
	// table; it becomes a list again like the page on load.
	document.addEventListener( 'taxmod:replaced', alle );
}() );
