/**
 * Stefan 24.12. (C2): a failure is said in the page's message field (messages.js), a browser box only where the page has none.
 */
function taxmodSayBad( text ) {
	if ( window.taxmodMessage ) {
		window.taxmodMessage( text, 'bad' );
	} else {
		window.alert( text );
	}
}

/**
 * Der gemeinsame Auswahlbaum der Knotenseite (D-815, D-821).
 *
 * ⚠️ **Ein Baum je Seite statt einer je Stelle.** Sein Wort: «one shared window for the whole page». Der Öffner trägt, wohin die
 * Wahl geht (das versteckte Feld hinter ihm), was gewählt ist, was hier nicht gewählt werden kann und welcher Ast offen steht; das
 * Skript richtet den einen Baum dafür her und öffnet ihn. «OK» trägt die Wahl ein und schickt den Akt ab, wo einer dahintersteht;
 * «Abbrechen» legt zurück wie jeder Dialog (D-804). *Ohne Skript gibt es diesen Dialog nicht — «3 ok».*
 */
( function () {
	'use strict';

	var aktuell = null;

	function liste( wert ) {
		return ( wert || '' ).split( ',' ).filter( function ( eines ) {
			return eines !== '';
		} );
	}

	function herrichten( huelle, oeffner ) {
		var gesperrt = liste( oeffner.getAttribute( 'data-barred' ) );
		var offen    = liste( oeffner.getAttribute( 'data-open' ) );
		var gewaehlt = oeffner.getAttribute( 'data-chosen' ) || '';
		var zeilen   = huelle.querySelectorAll( '.taxmod-tree-row' );
		var vater    = {};
		var stapel   = [];
		var ids      = [];
		var i;

		for ( i = 0; i < zeilen.length; i++ ) {
			var tiefe = parseInt( zeilen[ i ].getAttribute( 'data-depth' ), 10 );
			var radio = zeilen[ i ].querySelector( 'input[type="radio"]' );
			var zelle = zeilen[ i ].querySelector( '.taxmod-tree-node' );
			var id    = radio ? radio.value : ( zelle && zelle.id ? zelle.id.replace( /^.*-/, '' ) : '' );

			stapel[ tiefe ] = id;
			stapel.length   = tiefe + 1;
			vater[ id ]     = tiefe > 0 ? stapel[ tiefe - 1 ] : null;
			ids[ i ]        = id;

			if ( radio ) {
				var aus = gesperrt.indexOf( id ) !== -1;

				radio.disabled = aus;
				radio.checked  = ! aus && id === gewaehlt;
				zeilen[ i ].classList.toggle( 'taxmod-pick-barred', aus );
			}
		}

		// ⚠️ *Offen stehen der Einstiegsast mit seinem Weg und der Weg zum Gewählten — der Gewählte selbst bleibt zu (D-615).*
		var auf = {};

		function mitWeg( id ) {
			while ( id !== null && id !== undefined && id !== '' ) {
				auf[ id ] = true;
				id = vater[ id ];
			}
		}

		offen.forEach( mitWeg );

		if ( gewaehlt !== '' ) {
			mitWeg( vater[ gewaehlt ] );
		}

		var nummer = 0;

		baumZeigen( huelle, function () {
			return auf[ ids[ nummer++ ] ] === true;
		} );
	}

	// *Welche Zeilen zu sehen sind, sagt die eine Wanderung (`assets/tree-show.js`, Abhängigkeit dieses Skripts, D-1418).*
	function baumZeigen( wurzel, offen ) {
		window.taxmodTreeShow( wurzel, offen );
	}

	/**
	 * ⚠️ **Der Baum steht nicht in der Seite, nur seine Adresse** (Ladezeit S1, nach D-898) — *gemessen 17.11.: ~360 KB in jeder
	 * Knotenseite. Beim ersten Öffnen holt ihn derselbe Weg wie einen grossen Satzdialog-Körper; danach klickt der Öffner noch einmal.*
	 */
	function geholt( huelle, oeffner ) {
		return typeof window.taxmodLaterPart !== 'function' || window.taxmodLaterPart( huelle, function () {
			oeffner.click();
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var oeffner = event.target instanceof Element ? event.target.closest( '.taxmod-pick-open' ) : null;

		if ( ! oeffner ) {
			return;
		}

		event.preventDefault();

		var huelle   = document.querySelector( '.taxmod-shared-pick' );

		if ( huelle && ! geholt( huelle, oeffner ) ) {
			return;
		}

		var schalter = huelle ? huelle.querySelector( '.taxmod-dialog-switch' ) : null;

		if ( ! schalter ) {
			return;
		}

		aktuell = oeffner;
		herrichten( huelle, oeffner );

		var kopf = huelle.querySelector( '.taxmod-chooser-current' );

		if ( kopf ) {
			kopf.textContent = oeffner.getAttribute( 'title' ) || '';
		}

		schalter.checked = true;
		schalter.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );

	document.addEventListener( 'click', function ( event ) {
		var ok = event.target instanceof Element ? event.target.closest( '.taxmod-shared-pick .taxmod-dialog-ok' ) : null;

		if ( ! ok || ! aktuell ) {
			return;
		}

		var oeffner = aktuell;
		var radio   = ok.closest( '.taxmod-shared-pick' ).querySelector( 'input[type="radio"]:checked' );

		aktuell = null;

		if ( ! radio ) {
			return;
		}

		var feld = oeffner.nextElementSibling;

		if ( feld && feld.matches( 'input[type="hidden"]' ) ) {
			feld.value = radio.value;

			// D-1551: a value written by a script is a choice too.
			if ( window.taxmodChosen ) {
				window.taxmodChosen( feld );
			}
		}

		oeffner.setAttribute( 'data-chosen', radio.value );

		var zeile   = radio.closest( '.taxmod-chooser-row' );
		var name    = zeile ? zeile.querySelector( '.taxmod-tree-label' ) : null;
		var anzeige = oeffner.parentNode ? oeffner.parentNode.querySelector( '.taxmod-chosen' ) : null;

		if ( anzeige && name ) {
			if ( anzeige.tagName === 'INPUT' ) {
				anzeige.value = name.textContent;
			} else {
				anzeige.textContent = name.textContent;
			}
		}

		// ⚠️ *Ein Öffner, der den gewählten Namen selbst zeigt (ein Verweis auf den ganzen Baum), trägt ihn danach.*
		if ( oeffner.getAttribute( 'data-names' ) === '1' && name ) {
			oeffner.textContent = name.textContent;
		}

		var senden = feld ? feld.nextElementSibling : null;

		if ( senden && senden.matches( '.taxmod-pick-submit' ) && senden.form ) {
			if ( senden.form.requestSubmit ) {
				senden.form.requestSubmit( senden );
			} else {
				senden.click();
			}
		}
	} );
} )();

/**
 * The modelling screen keeps its scroll position across a page change.
 *
 * ⚠️ **This is the first script on this screen and that was a decision, not a convenience**
 * (D-408). Everything else here is deliberately scriptless: `form="…"` submits a panel from
 * outside it, a nameless checkbox opens the chooser dialog, `<details>` holds the fold state.
 * A `#fragment` — the scriptless answer — can only *place* a row, never *preserve* an offset,
 * and the owner picked the script knowingly.
 *
 * ⚠️ **It restores what actually scrolls, which took three wrong answers to establish** (D-420).
 * The first version saved `.taxmod-tree`'s `scrollTop` — and that element is a **table with no
 * `overflow`**, so it never scrolls and the value was always zero. *The script had been
 * faithfully saving and restoring nothing while three other things were blamed: a fragment, a
 * margin, and a listener that recorded its own competition.*
 *
 * ⚠️ **What it must not become.** It restores two numbers. It does not render, submit, validate
 * or fetch, and nothing on the screen may come to depend on it.
 */
( function () {
	'use strict';

	// Per tab, not in the URL: a bookmarked address should not carry somebody's scroll offset,
	// and two tabs on the same model are two places to be looking.
	var KEY = 'taxmod.scroll';

	/**
	 * ⚠️ **The page is the scroller, and any pane that grows one later is the other.** Both are
	 * saved, because which of them holds the offset is a layout decision that has already changed
	 * once — the owner asked for the tree to get its own scrollbar, and today it has none.
	 */
	function pane() {
		return document.querySelector( '.taxmod-tree-pane' );
	}

	// ⚠️ **Read once, at the very top, before anything can scroll.** An earlier version re-read it
	// inside every restore — and the browser's own jump to a `#fragment` fires a scroll event, so
	// the watcher below saved *that* position and the next restore put the page back where the
	// browser had gone. *Three restore points reading an overwritten value are three ways to do
	// nothing.*
	//
	// ⚠️ Storage can throw rather than merely come back empty — a private window, cleared site data,
	// a browser set to refuse it. A screen that fails to load because a preference could not be read
	// would be worse than one that starts at the top.
	var saved = null;
	var SPRUNG = 'taxmod.sprung';
	var springen = false;

	try {
		saved = JSON.parse( window.sessionStorage.getItem( KEY ) || 'null' );
		springen = window.sessionStorage.getItem( SPRUNG ) === '1';
		window.sessionStorage.removeItem( SPRUNG );
	} catch ( e ) {
		saved = null;
	}

	// *Die Wahl steht an der Seite (`data-taxmod-tree-click`); gemerkt wird nur, dass der nächste Aufbau aus einem Baumklick kommt.*
	document.addEventListener( 'click', function ( ereignis ) {
		var link = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-tree-pane a[href]:not(.taxmod-tree-fold-box)' ) : null;
		var seite = link ? link.closest( '[data-taxmod-tree-click]' ) : null;

		if ( ! seite || seite.getAttribute( 'data-taxmod-tree-click' ) !== 'jump' ) {
			return;
		}

		try {
			window.sessionStorage.setItem( SPRUNG, '1' );
		} catch ( e ) {
			// Ohne Speicher bleibt die Seite stehen — die Vorgabe.
		}
	} );

	function restore() {
		// ⚠️ **Ein Anker in der Adresse geht vor** (D-788) — sein Befund: *«Wenn ich auf eine Zeile klicke, dann springt der
		// Bildschirm ganz nach oben … er sollte … in der Eingabe anhalten.»* *Der geöffnete Satz bringt `#taxmod-preview-edit`
		// mit; die gemerkte Stelle gehört zur Seite davor und würde ihn wegschieben.*
		var anker = window.location.hash ? document.getElementById( window.location.hash.slice( 1 ) ) : null;

		if ( anker ) {
			anker.scrollIntoView( { block: 'start' } );

			return;
		}

		// ⚠️ **Ein Klick im Baum springt nach oben, wenn die Konfiguration es sagt** (D-807) — sein Wort: «if selecting something in the
		// tree it should jump to top, this should be switchable, stay or jump … default would be stay».
		if ( springen ) {
			window.scrollTo( 0, 0 );

			return;
		}

		if ( ! saved ) {
			return;
		}

		if ( typeof saved.page === 'number' ) {
			// ⚠️ *A stale offset — the tree got shorter because a branch is folded — is clamped by the
			// browser, so what remains visible is the bottom of the page rather than a wrong place.*
			window.scrollTo( 0, saved.page );
		}

		var tree = pane();

		if ( tree && typeof saved.tree === 'number' ) {
			tree.scrollTop = saved.tree;
		}
	}

	function save() {
		var tree = pane();

		try {
			window.sessionStorage.setItem( KEY, JSON.stringify( {
				page: window.scrollY || window.pageYOffset || 0,
				tree: tree ? tree.scrollTop : 0
			} ) );
		} catch ( e ) {
			// Nothing to do and nothing to report: the next load simply starts at the top.
		}
	}

	function watch() {
		var pending = false;

		function note() {
			// One write per frame at most. A scroll event fires far more often than a person changes
			// their mind about where they are.
			if ( pending ) {
				return;
			}

			pending = true;

			window.requestAnimationFrame( function () {
				pending = false;
				save();
			} );
		}

		window.addEventListener( 'scroll', note, { passive: true } );

		var tree = pane();

		if ( tree ) {
			tree.addEventListener( 'scroll', note, { passive: true } );
		}
	}

	restore();

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', restore );
	}

	// ⚠️ **The watcher starts only after the last restore, and the order is part of the fix.** While
	// it was attached earlier it recorded whatever the browser did on its own, which is
	// indistinguishable from not watching at all.
	window.addEventListener( 'load', function () {
		restore();
		watch();
	} );

	// ⚠️ **Ein Klick, der die Seite nicht mehr neu lädt** (Ladezeit S3, D-1417) — *`assets/live.js` setzt sie an Ort und Stelle; der Ort
	// bleibt, wie er war. Nur was ein Neuladen sonst täte, geschieht hier: ein Anker der neuen Adresse (D-788) und «springen» nach einem
	// Baumklick (D-807).*
	document.addEventListener( 'taxmod:navigated', function () {
		var sprung = false;

		try {
			sprung = window.sessionStorage.getItem( SPRUNG ) === '1';
			window.sessionStorage.removeItem( SPRUNG );
		} catch ( e ) {
			sprung = false;
		}

		var anker = window.location.hash ? document.getElementById( window.location.hash.slice( 1 ) ) : null;

		if ( anker ) {
			anker.scrollIntoView( { block: 'start' } );
		} else if ( sprung ) {
			window.scrollTo( 0, 0 );
		}
	} );
} )();

/**
 * The chooser dialog closes on Escape and keeps the focus inside while it is open.
 *
 * ⚠️ **This is the whole of [list row 26](../docs/NewConcept/97-implementation-plan.md#the-working-list)**,
 * and the row's own reservation has expired: it said *«this screen has had **no** script at all, so
 * adding the first line of it is a decision rather than a detail»* — the first line arrived with
 * D-408 above. So this is an addition to a script that exists, not a new dependency.
 *
 * ⚠️ **The dialog stays scriptless in the part that matters.** A nameless checkbox holds the open
 * state, a `<label>` flips it, the shade closes it on a click — all of that keeps working with
 * JavaScript switched off. **What script adds is the two things a real `<dialog>` gives and CSS
 * cannot: Escape, and focus that does not wander out of an open overlay.**
 *
 * ⚠️ *The focus goes back to the **checkbox** and not to the opener, because the opener is a
 * `<label>` and a label is not focusable. The stylesheet already draws the ring on the label when the
 * checkbox has focus (`.taxmod-dialog-switch:focus-visible + .taxmod-dialog-open`), so returning it
 * there looks like returning it to the button.*
 */
( function () {
	'use strict';

	var SWITCH = '.taxmod-dialog-switch';
	var PANEL  = '.taxmod-dialog-panel';

	// ⚠️ *`:not([disabled])` matters: a greyed control is drawn rather than removed (D-370), so an
	// open dialog can hold buttons that must not receive the focus.*
	var REACHABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]),'
		+ ' textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

	/** Every switch that is currently on, in document order. */
	function open() {
		return Array.prototype.filter.call(
			document.querySelectorAll( SWITCH ),
			function ( one ) {
				return one.checked;
			}
		);
	}

	/**
	 * The dialog that Escape should close.
	 *
	 * ⚠️ *The one holding the focus first, the last-opened otherwise. **Two dialogs can be open at
	 * once** — the CSS makes each independent — and closing all of them on one Escape would take away
	 * a state the person did not ask to lose.*
	 */
	function topmost() {
		var switches = open();

		if ( switches.length === 0 ) {
			return null;
		}

		// *From the innermost: a chooser standing inside a dialog (D-1467) is later in the page than the dialog around it, and both
		// hold the focus — Escape closes the list, not the dialog (D-1488).*
		for ( var i = switches.length - 1; i >= 0; i-- ) {
			var panel = panelOf( switches[ i ] );

			if ( panel && panel.contains( document.activeElement ) ) {
				return switches[ i ];
			}
		}

		return switches[ switches.length - 1 ];
	}

	function panelOf( theSwitch ) {
		var chooser = theSwitch.closest( '.taxmod-chooser' );

		return chooser ? chooser.querySelector( PANEL ) : null;
	}

	function reachableIn( panel ) {
		return Array.prototype.filter.call(
			panel.querySelectorAll( REACHABLE ),
			function ( one ) {
				// ⚠️ *A zero-size element is one CSS is hiding — a collapsed `<details>`, a pane the
				// layout dropped. Handing the focus to it puts the caret somewhere invisible.*
				return one.offsetWidth > 0 || one.offsetHeight > 0;
			}
		);
	}

	// ⚠️ **Was beim Öffnen gewählt war, legt «Abbrechen» zurück** (D-804) — sein Wort: «they should have buttons ok/confirm, cancel».
	// *Beim Öffnen wird der Zustand jedes Bedienelements im Dialog und die Beschriftung des Öffners gemerkt; «Abbrechen», das ✕ und
	// Escape legen ihn zurück, «OK» behält, was jetzt gilt.*
	var gemerkt = new WeakMap();

	function merken( theSwitch ) {
		var chooser = theSwitch.closest( '.taxmod-chooser' );

		if ( ! chooser ) {
			return;
		}

		var oeffner = chooser.querySelector( ':scope > .taxmod-dialog-open, :scope > .taxmod-record-dialog-open' );
		var kopf = chooser.querySelector( '.taxmod-chooser-current' );

		gemerkt.set( theSwitch, {
			felder: Array.prototype.map.call( chooser.querySelectorAll( '.taxmod-dialog-panel input, .taxmod-dialog-panel select' ), function ( feld ) {
				return { feld: feld, checked: feld.checked, value: feld.value };
			} ),
			oeffner: oeffner ? { html: oeffner.innerHTML, klasse: oeffner.className } : null,
			kopf: kopf ? kopf.innerHTML : null
		} );
	}

	// ⚠️ **Gewählt: Wort und Mülleimer; nichts: Suchfeld** (D-851) — *auch nach einer Wahl im Dialog, nicht erst nach dem Speichern. Sein
	// Befund am 2026-11-03: «warum bei palzarte eine box noch davor ist» — das Suchfeld blieb neben der frischen Wahl stehen (D-1138).*
	// *Auf `window`, weil die Wahl im Dialog und das «Abbrechen» in zwei Teilen dieses Skripts stehen.*
	window.taxmodWahlZeigen = function ( wahl ) {
		if ( ! wahl || wahl.classList.contains( 'taxmod-record-remote' ) ) {
			return;
		}

		// *Auch der Knotenbaum eines Felds, das leer bleiben darf, steht in dieser Hülle (aroundNodeDialog).*
		var an       = wahl.querySelector( '.taxmod-record-tree input[type="radio"]:checked, .taxmod-chooser-tree input[type="radio"]:checked' );
		var gesetzt  = !! an && an.value !== '';
		var feld     = wahl.querySelector( '.taxmod-record-quick' );
		var muell    = wahl.querySelector( '.taxmod-record-clear' );

		wahl.classList.toggle( 'taxmod-record-taken', gesetzt );

		if ( feld ) {
			feld.hidden = gesetzt;
		}

		if ( muell ) {
			muell.hidden = ! gesetzt;
		}

		// WCAG 2.5.3 (Prüftor zu #998): *zeigt der Öffner eine Wahl, ist sie sein Name — das Wort des Felds steht dann nur im Tooltip;
		// ohne Wahl («—») heisst er wie das Feld.*
		wahl.querySelectorAll( '.taxmod-record-dialog-open[data-taxmod-name], .taxmod-dialog-open[data-taxmod-name]' ).forEach( function ( oeffner ) {
			if ( gesetzt ) {
				oeffner.removeAttribute( 'aria-label' );
			} else {
				oeffner.setAttribute( 'aria-label', oeffner.getAttribute( 'data-taxmod-name' ) || '' );
			}
		} );
	};

	function zuruecklegen( theSwitch ) {
		var stand = gemerkt.get( theSwitch );
		var chooser = theSwitch.closest( '.taxmod-chooser' );

		if ( ! stand || ! chooser ) {
			return;
		}

		stand.felder.forEach( function ( eintrag ) {
			eintrag.feld.checked = eintrag.checked;
			eintrag.feld.value = eintrag.value;
		} );

		var oeffner = chooser.querySelector( ':scope > .taxmod-dialog-open, :scope > .taxmod-record-dialog-open' );
		var kopf = chooser.querySelector( '.taxmod-chooser-current' );

		if ( oeffner && stand.oeffner ) {
			oeffner.innerHTML = stand.oeffner.html;
			oeffner.className = stand.oeffner.klasse;
		}

		if ( kopf && stand.kopf !== null ) {
			kopf.innerHTML = stand.kopf;
		}

		window.taxmodWahlZeigen( chooser.closest( '.taxmod-record-pick' ) );
	}

	document.addEventListener( 'click', function ( event ) {
		var abbruch = event.target instanceof Element ? event.target.closest( '.taxmod-dialog-cancel' ) : null;
		var chooser = abbruch ? abbruch.closest( '.taxmod-chooser' ) : null;
		var theSwitch = chooser ? chooser.querySelector( SWITCH ) : null;

		if ( theSwitch ) {
			zuruecklegen( theSwitch );
		}
	}, true );

	function close( theSwitch ) {
		zuruecklegen( theSwitch );
		theSwitch.checked = false;

		// ⚠️ *Back to the switch, which is the focusable half of the opener. Without this the focus
		// stays on a control inside a panel that is now `display:none`, and the browser drops it to
		// the top of the document — the person loses their place entirely.*
		theSwitch.focus();
	}

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' ) {
			var theSwitch = topmost();

			if ( theSwitch !== null ) {
				// ⚠️ *Only when a dialog is actually open: Escape belongs to whatever else wants it —
				// a `<details>`, a native picker — the rest of the time.*
				event.preventDefault();
				close( theSwitch );
			}

			return;
		}

		if ( event.key !== 'Tab' ) {
			return;
		}

		var current = topmost();

		if ( current === null ) {
			return;
		}

		var panel = panelOf( current );

		if ( ! panel ) {
			return;
		}

		var stops = reachableIn( panel );

		if ( stops.length === 0 ) {
			return;
		}

		var first = stops[ 0 ];
		var last  = stops[ stops.length - 1 ];

		// ⚠️ **The wrap is the trap.** *Tabbing off the last control would otherwise walk into the page
		// behind the shade, where every click is intercepted — the focus would be somewhere the mouse
		// cannot reach.*
		if ( ! panel.contains( document.activeElement ) ) {
			event.preventDefault();
			( event.shiftKey ? last : first ).focus();

			return;
		}

		if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();

			return;
		}

		if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	} );

	// ⚠️ **On opening, the focus moves in.** *Otherwise a keyboard user flips the switch and their next
	// Tab lands on whatever follows the checkbox in the document — outside the dialog they just opened.*
	document.addEventListener( 'change', function ( event ) {
		var target = event.target;

		if ( ! target || ! target.matches || ! target.matches( SWITCH ) || ! target.checked ) {
			return;
		}

		merken( target );

		var panel = panelOf( target );

		window.setTimeout( function () {
			baumGleichOffen( target, panel );

			if ( window.taxmodKnotenVorwaehlen ) {
				window.taxmodKnotenVorwaehlen( target.closest( '.taxmod-chooser' ) );
			}

			// *A tree standing in the dialog shows its chosen row, inside its own box (his wish 2026-11-18 19:52: «der Ast
			// zumindest vorausgewählt»).*
			( panel || document ).querySelectorAll( '.taxmod-chooser-tree' ).forEach( function ( liste ) {
				var an  = liste.querySelector( '.taxmod-tree-row input[type="radio"]:checked' );
				var row = an ? an.closest( '.taxmod-tree-row' ) : null;

				if ( row && row.offsetParent !== null ) {
					liste.scrollTop += row.getBoundingClientRect().top - liste.getBoundingClientRect().top - liste.clientHeight / 3;
				}
			} );
		}, 0 );

		if ( ! panel ) {
			return;
		}

		var stops = reachableIn( panel );

		if ( stops.length > 0 ) {
			stops[ 0 ].focus();
		}
	} );
	/**
	 * Stefan 02.01.2027 («Und es ist auch wieder verdeckt … ich muss erst auf die Buttons drücken. Ich dachte, das hätten wir endlich
	 * geklärt, dass es inline im Dialog ist»): ein Dialog mit mehreren Feldern und genau einem Baumwähler (Umbuchen, Falsches Material,
	 * Sammelumbuchen …) zeigt den Baum sofort offen unter seinem Feld — nicht erst nach einem Klick aufs Baumsymbol (ersetzt D-1488
	 * «zu, bis Feld oder Baumknopf ihn öffnen» für diesen Fall). Er bleibt nach einer Wahl offen; das Feld zeigt die Wahl.
	 * Mehrere Wähler in einem Dialog klappen weiter einzeln auf, sonst stünden mehrere Bäume übereinander.
	 * Geprüft von scripts/dev/tree-in-dialog-open-check.js.
	 */
	function baumGleichOffen( aussen, panel ) {
		var huelle = aussen.closest( '.taxmod-chooser' );

		// *Nur ein Dialog, der selbst kein Wähler ist, und nur solange er offen ist (der Ein-Feld-Dialog wird zum Baumdialog).*
		if ( ! panel || ! aussen.checked || ! huelle || huelle.classList.contains( 'taxmod-pick' ) ) {
			return;
		}

		var innen = Array.prototype.filter.call( panel.querySelectorAll( '.taxmod-chooser.taxmod-pick > ' + SWITCH ), function ( schalter ) {
			return schalter.parentNode.parentNode && schalter.parentNode.parentNode.closest( PANEL ) === panel;
		} );

		if ( innen.length !== 1 || innen[ 0 ].checked ) {
			return;
		}

		innen[ 0 ].parentNode.setAttribute( 'data-taxmod-stays-open', '1' );
		innen[ 0 ].checked = true;
		innen[ 0 ].dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	window.taxmodBaumGleichOffen = baumGleichOffen;

	/**
	 * Das Suchfeld im Auswahldialog -- TASK-031.
	 *
	 * Der Baum ist eine flache Folge von Zeilen mit Einrueckung, keine Verschachtelung im DOM.
	 * Zeilen ohne Treffer verschwinden; die Vaeter eines Treffers bleiben als Weg stehen, grau.
	 *
	 * F48 (Earth-e2e 19.12.): *«Platinen» im Verschieben-Dialog traf zwei gleichnamige Knoten (Materialgruppe und eine Liste unter
	 * den Typen) — ohne Vaeter waren sie nicht zu unterscheiden.* Wie der Baumdialog (D-1087): ein Treffer mit allen Knoten ueber ihm.
	 */
	document.addEventListener( 'input', function ( event ) {
		var feld = event.target;

		if ( ! feld || ! feld.matches || ! feld.matches( '.taxmod-tree-filter' ) ) {
			return;
		}

		if ( feld.name ) {
			return;
		}

		var panel = feld.closest( '.taxmod-tree' );

		if ( ! panel ) {
			return;
		}

		// Stefan 02.01.2027 («nach WA Platinen gesucht … findet er nicht»): jedes Wort für sich, in beliebiger Reihenfolge, im Namen der
		// Zeile, im Weg über ihr («Verkauf Platinen» findet «Verkauf › Verkauf Platinen und Kits», auch «Platinen Verkauf») oder in ihrer
		// Nummer («128210», «K-128210»).
		var woerter = feld.value.trim().toLowerCase().split( /\s+/ ).filter( Boolean ).map( function ( wort ) {
			return wort.replace( /^[a-z]-(?=\d+$)/, '' );
		} );
		var zeilen  = panel.querySelectorAll( '.taxmod-tree-row' );
		var treffer = [];
		var weg     = [];
		var stapel  = [];
		var texte   = [];
		var i;

		// *Leeres Suchfeld: der Klappzustand gilt wieder. Vorher bekam jede Zeile die Trefferklasse und stand offen da, während die Pfeile
		// «zu» zeigten — der erste Klick schien nichts zu tun, erst der zweite klappte zu (Stefan 02.01.2027).*
		if ( woerter.length === 0 ) {
			for ( i = 0; i < zeilen.length; i++ ) {
				zeilen[ i ].style.removeProperty( 'display' );
				zeilen[ i ].classList.remove( 'taxmod-tree-row-hit', 'taxmod-tree-row-way', 'taxmod-tree-row-miss' );
			}

			return;
		}

		for ( i = 0; i < zeilen.length; i++ ) {
			var name  = zeilen[ i ].querySelector( '.taxmod-chooser-name' )
				|| zeilen[ i ].querySelector( '.taxmod-tree-label' );
			var knopf = zeilen[ i ].querySelector( 'input[type="radio"]' );
			var tiefe = parseInt( zeilen[ i ].getAttribute( 'data-depth' ) || '0', 10 );

			stapel[ tiefe ] = i;
			stapel.length   = tiefe + 1;
			texte[ i ]      = ( name ? name.textContent.toLowerCase() : '' ) + ' ' + ( knopf && knopf.value ? knopf.value : '' );

			var ganz = texte[ i ];

			for ( var drueber = 0; drueber < tiefe; drueber++ ) {
				if ( stapel[ drueber ] !== undefined ) {
					ganz += ' ' + texte[ stapel[ drueber ] ];
				}
			}

			// *Der Treffer ist die Zeile, deren eigener Name wenigstens ein Wort trägt; der Weg allein macht keine Zeile zum Treffer.*
			treffer[ i ] = woerter.every( function ( wort ) {
				return ganz.indexOf( wort ) !== -1;
			} ) && woerter.some( function ( wort ) {
				return texte[ i ].indexOf( wort ) !== -1;
			} );

			if ( treffer[ i ] ) {
				for ( var oben = 0; oben < tiefe; oben++ ) {
					if ( stapel[ oben ] !== undefined ) {
						weg[ stapel[ oben ] ] = true;
					}
				}
			}
		}

		// Treffer zeigen, auch unter zugeklappten Vätern (wie vorher 'flex' im style-Attribut); seit G7 (Design-Crawl 09.12.)
		// über Klassen, die Gestalt der Zeile (display:flex) steht in admin.css.
		for ( i = 0; i < zeilen.length; i++ ) {
			var nurWeg = ! treffer[ i ] && weg[ i ] === true;

			zeilen[ i ].style.removeProperty( 'display' );
			zeilen[ i ].classList.toggle( 'taxmod-tree-row-hit', treffer[ i ] || nurWeg );
			zeilen[ i ].classList.toggle( 'taxmod-tree-row-way', nurWeg );
			zeilen[ i ].classList.toggle( 'taxmod-tree-row-miss', ! treffer[ i ] && ! nurWeg );
		}
	} );

	/**
	 * Das Suchfeld im Modellbaum sucht nach einer kurzen Pause, nicht erst auf Enter.
	 *
	 * Sein Befund: "da muss man erst enter druecken damit es filtert". Das Feld hier traegt einen
	 * Namen -- der Server sucht (siehe TreeRenderer und NodesScreen::searchTerm) -- und jede
	 * Eingabe wuerde sonst sofort die Seite neu laden. Deshalb wartet dieses Skript, bis eine
	 * halbe Sekunde lang nichts mehr getippt wurde, und schickt das Formular dann selbst ab --
	 * seit D-1340 ohne Neuladen: assets/live.js tauscht nur den Baum.
	 */
	( function () {
		var WARTEZEIT = 500;
		var anstehend = null;

		document.addEventListener( 'input', function ( event ) {
			var feld = event.target;

			if ( ! feld || ! feld.matches || ! feld.matches( '.taxmod-tree-filter[name]' ) ) {
				return;
			}

			var formular = feld.form;

			if ( ! formular ) {
				return;
			}

			if ( anstehend ) {
				window.clearTimeout( anstehend );
			}

			anstehend = window.setTimeout( function () {
				anstehend = null;
				formular.requestSubmit ? formular.requestSubmit() : formular.submit();
			}, WARTEZEIT );
		} );

		// ⚠️ *Die Fokusmarke in der Session ist mit D-1340 gegangen: das Formular laedt die Seite nicht mehr
		// (assets/live.js), das Feld bleibt dasselbe Element mit Fokus und Schreibmarke.*
	} )();

	/**
	 * Auf- und Zuklappen im Auswahldialog -- TASK-035.
	 *
	 * Auf der Seite ist der Klapper ein Link und braucht kein Skript. Im Dialog kann er keiner sein:
	 * der Dialog wird von einer angehakten Checkbox offengehalten, und ein Seitenneuaufbau schliesst
	 * ihn. Deshalb traegt er dort href='#' und diese Behandlung.
	 *
	 * Der Baum ist im Dokument flach, jede Zeile kennt nur ihre Tiefe. Ein Ast ist deshalb: alle
	 * folgenden Zeilen, bis wieder eine kommt, die nicht tiefer steht.
	 */
	document.addEventListener( 'click', function ( event ) {
		var klapper = event.target.closest ? event.target.closest( '.taxmod-tree-fold' ) : null;

		if ( ! klapper ) {
			return;
		}

		event.preventDefault();

		var zeile = klapper.closest( '.taxmod-tree-row' );

		if ( ! zeile ) {
			return;
		}

		var zu    = klapper.getAttribute( 'data-fold' ) === 'auf';
		var tiefe = parseInt( zeile.getAttribute( 'data-depth' ), 10 );
		var naechste = zeile.nextElementSibling;

		// \u26A0\uFE0F **Aufklappen zeigt genau eine Ebene, nicht den ganzen Ast** \u2014 sein Befund am
		// 2026-09-06: *\u00ABwenn ich auf einen andern knoten klicke wird der dann fast vollst\u00E4ndig
		// ausgeklappt, was nicht sein sollte nur der eine knoten soll aufgemacht werden\u00BB*.
		//
		// \u26A0\uFE0F *Hier stand `display = 'flex'` f\u00FCr **jede** tiefere Zeile bis zum Ende des Astes. Damit
		// klappte ein Klick auf `Model` sein ganzes Unterholz auf, gleich wie tief \u2014 und der
		// Klappzustand der Kinder war dabei egal, weil niemand ihn ansah.*
		//
		// \u26A0\uFE0F **Zuklappen nimmt dagegen den ganzen Ast mit**, und stellt seine Klapper auf \u00ABzu\u00BB:
		// *sonst st\u00FCnde ein Kind als \u00ABoffen\u00BB markiert da, w\u00E4hrend es versteckt ist, und der n\u00E4chste
		// Klick auf den Vater br\u00E4chte einen Ast zur\u00FCck, den niemand mehr im Sinn hatte.*
		while ( naechste && parseInt( naechste.getAttribute( 'data-depth' ), 10 ) > tiefe ) {
			var eigene = parseInt( naechste.getAttribute( 'data-depth' ), 10 );

			if ( zu ) {
				naechste.style.display = '';
				naechste.classList.remove( 'taxmod-tree-row-hit', 'taxmod-tree-row-miss', 'taxmod-tree-row-way' );
				naechste.classList.add( 'taxmod-tree-row-shut' );

				var innen = naechste.querySelector( '.taxmod-tree-fold' );

				if ( innen && innen.getAttribute( 'data-fold' ) === 'auf' ) {
					innen.setAttribute( 'data-fold', 'zu' );
					innen.innerHTML = '\u25B8';

					if ( window.taxmodTreeFoldName ) {
						window.taxmodTreeFoldName( innen, false );
					}
				}
			} else if ( eigene === tiefe + 1 ) {
				naechste.style.display = '';
				naechste.classList.remove( 'taxmod-tree-row-hit', 'taxmod-tree-row-miss', 'taxmod-tree-row-way' );
				naechste.classList.remove( 'taxmod-tree-row-shut' );
			}

			naechste = naechste.nextElementSibling;
		}

		klapper.setAttribute( 'data-fold', zu ? 'zu' : 'auf' );
		klapper.innerHTML = zu ? '\u25B8' : '\u25BE';

		if ( window.taxmodTreeFoldName ) {
			window.taxmodTreeFoldName( klapper, ! zu );
		}
	} );

	/**
	 * Waehlen schliesst den Dialog und schreibt den Knoten in die Zeile -- TASK-028.
	 *
	 * Auf sein Wort: "Benutzer drueckt auf Button, selektiert Knoten wie im Baum, Dialog schliesst
	 * sich, Knoten steht im Feld". Danach erst der Anlegen-Knopf.
	 *
	 * WICHTIG: Das gilt nur fuer den Dialog OHNE eigenen Knopf. Sein Befund am 2026-09-06: "man
	 * klickt den combined knoten an und der dialog geht zu aber nichts passiert auch speichern
	 * hilft nicht". Gemessen: der Verschiebedialog traegt seinen Knopf INNEN
	 * ({@see \Taxmod\Core\Renderer\DialogChooserRenderer::CONFIRM}) -- also nahm dieses Zuklappen
	 * dem Benutzer genau den Knopf weg, mit dem er haette bestaetigen muessen. Der Akt selbst war
	 * nie kaputt; er wurde nie abgeschickt. Deshalb: hat der Dialog einen Fuss, bleibt er offen und
	 * zeigt oben, was gewaehlt ist. Hat er keinen, schliesst er wie bisher.
	 */
	document.addEventListener( 'change', function ( event ) {
		var radio = event.target;

		if ( ! radio || ! radio.matches || ! radio.matches( '.taxmod-dialog-panel input[type="radio"]' ) ) {
			return;
		}

		var chooser = radio.closest( '.taxmod-chooser' );

		if ( ! chooser ) {
			return;
		}

		var name = radio.closest( '.taxmod-chooser-row' );
		var text = name ? name.querySelector( '.taxmod-tree-label' ) : null;
		var fuss = chooser.querySelector( '.taxmod-dialog-foot' );

		if ( fuss ) {
			// Der Dialog bestaetigt selbst: offen lassen, und im Kopf steht ab jetzt der gewaehlte
			// Knoten -- sonst waere der Klick ohne jede Rueckmeldung.
			var kopf = chooser.querySelector( '.taxmod-chooser-current' );

			if ( kopf && text ) {
				kopf.textContent = text.textContent;
			}

			// *Sein Befund am 2026-11-04: «nach auswahl wird platzart nicht angezeigt aber gesetzt wird es» -- ein Oeffner, der die Wahl
			// zeigt, traegt sie sofort; «Abbrechen» legt ihn zurueck wie den Kopf.*
			var zeigt = chooser.querySelector( ':scope > .taxmod-chooser-shows' );

			if ( zeigt && text ) {
				zeigt.textContent = text.textContent;
			}

			return;
		}

		var feld = chooser.parentNode ? chooser.parentNode.querySelector( '.taxmod-chosen' ) : null;

		if ( feld && text ) {
			feld.value = text.textContent;
		}

		var schalter = chooser.querySelector( '.taxmod-dialog-switch' );

		if ( schalter && ! chooser.hasAttribute( 'data-taxmod-stays-open' ) ) {
			schalter.checked = false;
		}
	} );

	/**
	 * Der Schalter «Knotennamen benutzen» -- TASK-026.
	 *
	 * Auf sein Wort: "Schalter umschalten, Feld wird geoeffnet, Name steht noch da". Das Feld wird
	 * also nur gesperrt und nicht geleert -- wer zurueckschaltet, findet seinen Namen wieder.
	 */
	document.addEventListener( 'change', function ( event ) {
		var schalter = event.target;

		if ( ! schalter || ! schalter.matches || ! schalter.matches( 'input[name="use_node_name"]' ) ) {
			return;
		}

		var form = schalter.closest( 'form' );
		var feld = form ? form.querySelector( 'input[name="name"]' ) : null;

		if ( feld ) {
			feld.disabled = schalter.checked;
		}
	} );

	/**
	 * Den Klappzustand beim Laden anwenden.
	 *
	 * Der Auswahldialog traegt ALLE Zeilen im Dokument - er muss, weil er ohne Neuaufbau klappen
	 * koennen soll. Welche Aeste zu sind, sagt data-fold am Klapper. Ohne diese Stelle stand die
	 * Marke da und niemand las sie: gemessen 24 Aeste auf zu und trotzdem 125 sichtbare Zeilen.
	 */
	function klappzustandAnwenden( wurzel ) {
		var zu = wurzel.querySelectorAll( '.taxmod-tree-fold[data-fold="zu"]' );

		for ( var i = 0; i < zu.length; i++ ) {
			var zeile = zu[ i ].closest( '.taxmod-tree-row' );

			if ( ! zeile ) {
				continue;
			}

			var tiefe    = parseInt( zeile.getAttribute( 'data-depth' ), 10 );
			var naechste = zeile.nextElementSibling;

			while ( naechste && parseInt( naechste.getAttribute( 'data-depth' ), 10 ) > tiefe ) {
				naechste.classList.add( 'taxmod-tree-row-shut' );
				naechste = naechste.nextElementSibling;
			}
		}
	}

	/**
	 * Eine geaenderte Einstellung wird sofort uebernommen -- die Seite zeichnet sich mit ihr neu.
	 *
	 * Auf sein Wort am 2026-09-06: "koennen wir einfuegen, dass bei Einstellungswechsel der Wert
	 * gleich uebernommen wird? (neu gezeichnet mit neuen Einstellungen)".
	 *
	 * WICHTIG: Nur Auswahlfelder und Schalter, nicht Textfelder. Ein Textfeld meldet seine
	 * Aenderung beim Verlassen, und ein Absenden mitten im Tippen naehme dem Benutzer die Zeile
	 * unter den Fingern weg.
	 *
	 * WICHTIG: Ohne Skript aendert sich nichts -- die Seite bleibt bedienbar, es kostet nur einen
	 * Klick auf Speichern mehr. Genau die Linie, die die Seitenansicht seit je haelt.
	 */
	document.addEventListener( 'change', function ( event ) {
		var feld = event.target;

		if ( ! feld || ! feld.matches ) {
			return;
		}

		if ( ! feld.matches( '.taxmod-setting-value select, .taxmod-setting-value input[type="checkbox"]' ) ) {
			return;
		}

		var form = feld.form || feld.closest( 'form' );

		if ( ! form ) {
			return;
		}

		if ( typeof form.requestSubmit === 'function' ) {
			form.requestSubmit();
		} else {
			form.submit();
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			klappzustandAnwenden( document );
		} );
	} else {
		klappzustandAnwenden( document );
	}

	// Ein getauschter Bereich (D-1340) kommt ohne Klappzustand an -- derselbe Weg wie beim Laden.
	document.addEventListener( 'taxmod:replaced', function ( ereignis ) {
		klappzustandAnwenden( ereignis.target );
	} );

} )();

/**
 * Der Einstellungsbereich einer Feldzeile — nachgeholt statt neu geladen.
 *
 * ⚠️ **Der Beschluss ist «nicht gelesen», nicht «versteckt»** (D-666). Der Server zeichnet den
 * Bereich nur, wenn er offen ist; ein `display:none` hätte ihn längst aufgelöst und mitgeschickt.
 * Dieses Stück ändert daran nichts — es holt denselben Bereich vom selben Kernaufruf, nur ohne die
 * ganze Seite neu zu zeichnen.
 *
 * ⚠️ **Ohne Skript funktioniert der Knopf trotzdem.** Er ist ein gewöhnlicher `<button name="do">`
 * im Formular seiner Zeile: abschicken, weiterleiten, Seite aufgeklappt neu. Dieses Stück fängt den
 * Klick nur ab, wenn es ihn auch bedienen kann — fehlt `fetch`, fehlt die Nonce oder antwortet der
 * Server nicht, geschieht **nichts**, und das Formular geht seinen alten Weg.
 *
 * ⚠️ *Es rendert nichts. Das Markup kommt fertig aus dem Kern (`R1`), hier wird es eingehängt.*
 */
( function () {
	'use strict';

	var AKT = 'toggle_field_settings';
	var HOL = 'taxmod_field_settings';

	/**
	 * Die Feldzeile, zu der dieser Knopf gehört.
	 *
	 * ⚠️ *Seit dem 2026-09-06 steht der Knopf in einer **eigenen** Zeile unter der Feldzeile — der
	 * Klappleiste, so wie im Bild, das er geschickt hat. Sie trägt selbst keine Kanten-Nummer, also
	 * ist die gesuchte Zeile die davor. `closest()` allein fände gar nichts mehr.*
	 */
	function zeileVon( knopf ) {
		var eigene = knopf.closest( 'tr' );

		if ( ! eigene ) {
			return null;
		}

		if ( eigene.hasAttribute( 'data-taxmod-relation' ) ) {
			return eigene;
		}

		var davor = eigene.previousElementSibling;

		return davor && davor.hasAttribute( 'data-taxmod-relation' ) ? davor : null;
	}

	/** Der Einstellungsbereich dieser Feldzeile, falls er schon geholt wurde. */
	function bereichVon( zeile ) {
		var naechste = zeile.nextElementSibling;

		// ⚠️ *Die Klappleiste steht dazwischen — eine Zeile weiter, und dann erst der Bereich.*
		while ( naechste && naechste.classList.contains( 'taxmod-field-fold' ) ) {
			naechste = naechste.nextElementSibling;
		}

		return naechste && naechste.classList.contains( 'taxmod-field-settings-row' ) ? naechste : null;
	}

	/**
	 * Das Dreieck sagt den Zustand — dieselben zwei Zeichen wie in der Baumzeile.
	 *
	 * ⚠️ *Der Server schreibt sie beim Zeichnen hin; hier werden sie umgestellt, weil ohne
	 * Seitenaufruf niemand sonst es tut. **Zwei Stellen für zwei Zeichen** — sie stehen im
	 * Kern (`FieldRowRenderer`) und hier, und mehr Stellen darf es nicht geben.*
	 */
	function zeichen( knopf, offen ) {
		var glyphe = knopf.querySelector( '.taxmod-icon-glyph' );

		if ( glyphe ) {
			glyphe.textContent = offen ? '▾' : '▸';
		}
	}

	var OFFEN = 'taxmod_open_rows';

	/**
	 * Die offenen Feldzeilen weitertragen — in der Adresse und in jedem Formular, das die Umstände der Seite mitschickt.
	 *
	 * ⚠️ *Sein Befund am 2026-12-02: «wenn ich ein feld ausblende minimiert sich die Feldansicht automatisch». Der Akt lief schon
	 * ohne Neuladen (D-1408), aber der Server kannte die per Skript geöffnete Zeile nicht: die Formulare trugen `taxmod_open_rows`
	 * nicht, die Antwort zeichnete die Zeile zu, und der Abgleich nahm sie weg. Ohne Skript setzt die Weiterleitung denselben
	 * Umstand (D-666) — hier wird er nur ohne Seitenaufruf nachgetragen.*
	 */
	function offeneZeilenTragen( kante, offen ) {
		var url = new URL( window.location.href );
		var menge = ( url.searchParams.get( OFFEN ) || '' ).split( ',' ).filter( function ( eine ) {
			return eine !== '' && eine !== kante;
		} );

		if ( offen ) {
			menge.push( kante );
		}

		var wert = menge.join( ',' );

		if ( wert === '' ) {
			url.searchParams.delete( OFFEN );
		} else {
			url.searchParams.set( OFFEN, wert );
		}

		window.history.replaceState( window.history.state, '', url.toString() );

		Array.prototype.forEach.call( document.forms, function ( form ) {
			if ( ( form.getAttribute( 'method' ) || '' ).toLowerCase() !== 'post' || ! form.querySelector( 'input[name="taxmod_open_for"], input[name="taxmod_collapsed"]' ) ) {
				return;
			}

			var feld = form.querySelector( 'input[name="' + OFFEN + '"]' );

			if ( ! feld ) {
				feld = document.createElement( 'input' );
				feld.type = 'hidden';
				feld.name = OFFEN;
				form.appendChild( feld );
			}

			feld.value = wert;
		} );
	}

	/** Die Adresse des Nachschlags, gebaut aus dem, was das Formular der Zeile ohnehin trägt. */
	function adresse( form, kante ) {
		var id = form.querySelector( 'input[name="id"]' );
		var nonce = form.querySelector( 'input[name="_taxmod_nonce"]' );

		var ziel = form.getAttribute( 'action' );

		if ( ! ziel || ! id || ! nonce ) {
			return null;
		}

		ziel = new URL( ziel, window.location.href ).href;

		return ziel
			+ ( ziel.indexOf( '?' ) === -1 ? '?' : '&' )
			+ 'action=' + encodeURIComponent( HOL )
			+ '&id=' + encodeURIComponent( id.value )
			+ '&relation=' + encodeURIComponent( kante )
			+ '&_taxmod_nonce=' + encodeURIComponent( nonce.value );
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target && ereignis.target.closest
			? ereignis.target.closest( 'button[name="do"][value="' + AKT + '"]' )
			: null;

		if ( ! knopf || typeof window.fetch !== 'function' ) {
			return;
		}

		var zeile = zeileVon( knopf );
		var form = knopf.form || knopf.closest( 'form' );

		if ( ! zeile || ! form ) {
			return;
		}

		var kante = zeile.getAttribute( 'data-taxmod-relation' );
		var offen = bereichVon( zeile );

		// ⚠️ **Zuklappen versteckt, es wirft nicht weg** — sein Wort am 2026-09-06: «beim
		// Wiederzuklappen müssen der geladene Abschnitt nicht zerstört werden, einmal geladen
		// bleibt erstmal bis die Seite geschlossen wird, damit es mit gespeichert werden kann.»
		//
		// ⚠️ *Und das ist kein Widerspruch zu D-666: der Beschluss sagt «nicht gelesen» über eine
		// Zeile, die **noch nie** offen war. Eine einmal geöffnete ist längst aufgelöst — sie
		// wieder wegzuwerfen kostete beim nächsten Aufklappen einen zweiten Nachschlag und
		// verlöre auf dem Weg dahin jede Eingabe, die noch nicht gespeichert ist.*
		if ( offen && offen.classList.contains( 'taxmod-field-settings-row' ) ) {
			ereignis.preventDefault();
			offen.hidden = ! offen.hidden;
			zeichen( knopf, ! offen.hidden );
			offeneZeilenTragen( kante, ! offen.hidden );

			return;
		}

		var url = adresse( form, kante );

		if ( ! url ) {
			return;
		}

		ereignis.preventDefault();

		fetch( url, { credentials: 'same-origin' } )
			.then( function ( antwort ) {
				if ( ! antwort.ok ) {
					throw new Error( 'nachschlag' );
				}

				return antwort.text();
			} )
			.then( function ( markup ) {
				var spalten = zeile.children.length;
				var neu = document.createElement( 'tr' );

				neu.className = 'taxmod-field-settings-row';
				neu.innerHTML = '<td colspan="' + spalten + '">' + markup + '</td>';

				// ⚠️ *Hinter die Klappleiste, nicht davor — sonst stünde der Bereich über seinem
				// eigenen Knopf.*
				var leiste = knopf.closest( 'tr' ) || zeile;

				leiste.parentNode.insertBefore( neu, leiste.nextSibling );
				zeichen( knopf, true );
				offeneZeilenTragen( kante, true );
			} )
			.catch( function () {
				// ⚠️ *Der alte Weg bleibt der Rückfall: das Formular abschicken, Seite neu.*
				if ( typeof form.requestSubmit === 'function' ) {
					form.requestSubmit( knopf );
				} else {
					form.submit();
				}
			} );
	} );

	// ⚠️ **Ein Klick auf die ganze Zeile öffnet den Satz in der Vorschau** (D-788) — sein Wort: «jetzt Klick auf die ganze
	// Zeile bauen». *Die Satznummer bleibt der Link und ohne Skript der Weg; hier wird nur ihr Ziel für den Rest der Zeile
	// geliehen. Wer in der Zeile etwas bedient — Verschieben, Löschen, einen Sprung, einen Dialog —, meint nicht die Zeile.*
	document.addEventListener( 'click', function ( ereignis ) {
		if ( ereignis.defaultPrevented || ereignis.button !== 0 || ereignis.metaKey || ereignis.ctrlKey || ereignis.shiftKey || ereignis.altKey ) {
			return;
		}

		var ziel = ereignis.target;

		if ( ! ( ziel instanceof Element ) || ziel.closest( 'a, button, input, select, textarea, label, summary, dialog, .taxmod-table-acts' ) ) {
			return;
		}

		// ⚠️ **Nur eine Zeile, deren eigener Satzlink in ihr selbst steht** (D-803) — *sein Befund: «dialog opens and if you click somewhere
		// else it closes». Hier stand «eine Zelle der Zeile enthält irgendwo einen Satzlink», und die Seite selbst ist eine Tabelle: ihre
		// rechte Zelle enthält die Satztabelle. Jeder Klick in einen Dialog der Vorschau sprang so zum ersten Satz und lud die Seite neu.*
		var link  = null;
		var zeile = ziel.closest( 'tr' );

		while ( zeile && ! link ) {
			link = Array.prototype.find.call( zeile.querySelectorAll( 'a.taxmod-record-open' ), function ( kandidat ) {
				return kandidat.closest( 'tr' ) === zeile;
			} ) || null;

			if ( ! link ) {
				zeile = zeile.parentElement ? zeile.parentElement.closest( 'tr' ) : null;
			}
		}

		// *Ein Klick in einem Dialog gehört dem Dialog, nie der Zeile dahinter.*
		if ( ! link || ziel.closest( '.taxmod-dialog' ) ) {
			return;
		}

		// ⚠️ *Wer Text markiert, will kopieren, nicht springen.*
		if ( window.getSelection && String( window.getSelection() ).length > 0 ) {
			return;
		}

		// *B1 (Stefan 24.12. «nicht neu laden»): the row follows its link the way a click on it would — live.js puts a view of this
		// page in place; a link to another tab or page loads as before.*
		if ( window.taxmodFollow && ( link.getAttribute( 'target' ) || '' ) === '' ) {
			window.taxmodFollow( link );
		} else {
			window.location.href = link.href;
		}
	} );

	// ⚠️ **Die Schreibweise der Elektronik** (D-792, Zeile 153) — sein Beispiel: *«user enter 1k and then all 1 k Ohm resistors will
	// appear or 1k7 all 1,7 K ohm resistors»*. *«1k7» wird zu den Wörtern «1.7» und «kilo», «4n7» zu «4.7» und «nano», «100p» zu «100»
	// und «pico»; ein Komma ist ein Punkt. Gross M ist mega, klein m milli — deshalb vor dem Kleinschreiben gelesen.*
	var PRAEFIXE = { p: 'pico', n: 'nano', u: 'micro', 'µ': 'micro', m: 'milli', k: 'kilo', K: 'kilo', M: 'mega', G: 'giga' };

	function suchwoerter( eingabe ) {
		var aus = [];

		String( eingabe ).split( /\s+/ ).filter( Boolean ).forEach( function ( wort ) {
			var treffer = /^(\d+(?:[.,]\d+)?)([pnuµmkKMG])(\d*)$/.exec( wort );

			if ( treffer ) {
				var zahl = treffer[ 3 ] ? treffer[ 1 ].replace( ',', '.' ) + ( treffer[ 1 ].indexOf( '.' ) === -1 && treffer[ 1 ].indexOf( ',' ) === -1 ? '.' : '' ) + treffer[ 3 ] : treffer[ 1 ].replace( ',', '.' );

				aus.push( zahl, PRAEFIXE[ treffer[ 2 ] ] );

				return;
			}

			aus.push( wort.replace( ',', '.' ).toLowerCase() );
		} );

		return aus;
	}

	// *Eine Zahl muss ein ganzes Wort treffen («1» trifft nicht «100»), jedes andere Wort den Anfang eines Wortes («smd» trifft «smd»,
	// «kera» trifft «keramik»).* N23 (Plan 2.0, liste-1.0.1: «Karton» fand «Maxibriefkarton» nicht): ein Wort ab drei Zeichen trifft
	// auch die Mitte eines Wortes, wie die Suche am Server («enthält», D-1357); kürzere bleiben beim Wortanfang.
	function passt( text, woerter ) {
		var teile = text.split( /\s+/ );

		return woerter.every( function ( wort ) {
			var zahl = /^\d+(?:\.\d+)?$/.test( wort );

			return teile.some( function ( teil ) {
				return zahl ? teil === wort : ( wort.length >= 3 ? teil.indexOf( wort ) !== -1 : teil.indexOf( wort ) === 0 );
			} );
		} );
	}

	// ⚠️ **Die Suche im Dialog der Satzauswahl** (D-791 Schritt 2) — *jedes Wort muss im Suchtext eines Satzes stehen; was nicht passt,
	// wird ausgeblendet, ein Ast ohne sichtbaren Satz auch, und ein Ast mit Treffern klappt auf. Leeres Feld: alles wieder da.*
	document.addEventListener( 'input', function ( ereignis ) {
		var feld = ereignis.target;

		if ( ! ( feld instanceof HTMLInputElement ) || ! feld.classList.contains( 'taxmod-record-search' ) ) {
			return;
		}

		var baum = feld.closest( '.taxmod-record-tree' );

		if ( ! baum ) {
			return;
		}

		var woerter = suchwoerter( feld.value );

		// *Gesucht wird über alle Knoten; leer geht es zurück zum Knoten der Wahl (D-1164).*
		baum.querySelectorAll( '.taxmod-record-group-off, .taxmod-record-node.is-active' ).forEach( function ( teil ) {
			teil.classList.remove( 'taxmod-record-group-off', 'is-active' );
		} );

		if ( woerter.length === 0 && window.taxmodKnotenVorwaehlen ) {
			window.taxmodKnotenVorwaehlen( baum.parentNode );
		}

		baum.querySelectorAll( '.taxmod-record-choice[data-taxmod-search]' ).forEach( function ( wahl ) {
			wahl.hidden = ! passt( wahl.getAttribute( 'data-taxmod-search' ) || '', woerter );
		} );

		// *Seit D-805 stehen die Sätze rechts in Gruppen je Knoten: eine Gruppe ohne Treffer verschwindet.*
		var mitTreffer = {};

		baum.querySelectorAll( '.taxmod-record-group' ).forEach( function ( gruppe ) {
			var treffer = gruppe.querySelector( '.taxmod-record-choice[data-taxmod-search]:not([hidden])' );

			gruppe.classList.toggle( 'taxmod-record-group-nomatch', woerter.length > 0 && ! treffer );

			if ( treffer ) {
				mitTreffer[ gruppe.getAttribute( 'data-taxmod-group' ) ] = true;
			}
		} );

		astFiltern( baum, woerter.length > 0 ? mitTreffer : null );
	} );

	// Gesamttest 2.0 (26.12.): *die Suche filtert auch den Baum links — ein Ast bleibt, wenn er selbst oder ein Ast darunter Treffer
	// hat, und steht offen; leer kommt der ganze Baum zurück.* `null`: keine Suche.
	function astFiltern( baum, mitTreffer ) {
		var aeste = Array.prototype.slice.call( baum.querySelectorAll( 'details.taxmod-record-branch' ) ).reverse();

		// *Von unten nach oben: ein Ast mit sichtbarem Unterast zählt als Treffer.*
		aeste.forEach( function ( ast ) {
			var knoten = ast.querySelector( ':scope > summary > .taxmod-record-node' );
			var nummer = knoten ? knoten.getAttribute( 'data-taxmod-group' ) : null;

			if ( mitTreffer === null ) {
				ast.hidden = false;

				if ( ast.hasAttribute( 'data-taxmod-was-open' ) ) {
					ast.open = ast.getAttribute( 'data-taxmod-was-open' ) === '1';
					ast.removeAttribute( 'data-taxmod-was-open' );
				}

				return;
			}

			if ( ! ast.hasAttribute( 'data-taxmod-was-open' ) ) {
				ast.setAttribute( 'data-taxmod-was-open', ast.open ? '1' : '0' );
			}

			var zeigen = ( nummer !== null && mitTreffer[ nummer ] === true ) || !! ast.querySelector( ':scope > details.taxmod-record-branch:not([hidden])' );

			ast.hidden = ! zeigen;
			ast.open = zeigen;
		} );
	}

	// ⚠️ **Das Suchfeld vor dem Satzdialog** (D-792, Zeile 153) — *tippen, darunter erscheinen die passenden Sätze aus dem Baum des
	// Dialogs; ein Klick (oder Enter für den ersten) setzt den Auswahlknopf im Dialog und schreibt den Satz in den Öffner. Findet sich
	// nichts, ist der Knopf daneben der Dialog.*
	// ⚠️ **Geteilte Satzdialoge** (D-866) — *sein Wort: «3. ja». Gleiche Körper stehen einmal als `<template>` am Ende der Seite; das Feld
	// trägt einen Platzhalter mit Name, Formular, Wert und der aktuellen Wahl. Beim ersten Anfassen wird die Vorlage geklont, ihre Knöpfe
	// bekommen Name und Formular des Feldes, und die Wahl steht im Baum statt doppelt.*
	// ⚠️ **Ein grosser Körper steht nicht in der Seite, nur seine Adresse** (D-898) — *er wird beim ersten Öffnen geholt, einmal je
	// Körper; wer in der Zwischenzeit fragt, wartet mit. Gemessen am 2026-09-21: die Satzauswahl «Models» war 171 KB gross.*
	var ladende = {};

	function vorlageBereit( vorlage, danach ) {
		var quelle = vorlage.getAttribute( 'data-taxmod-src' );

		if ( ! quelle ) {
			return true;
		}

		var schluessel = vorlage.getAttribute( 'data-taxmod-body' );

		if ( ladende[ schluessel ] ) {
			ladende[ schluessel ].push( danach );

			return false;
		}

		ladende[ schluessel ] = [ danach ];

		fetch( quelle, { credentials: 'same-origin' } ).then( function ( antwort ) {
			return antwort.ok ? antwort.text() : Promise.reject( antwort.status );
		} ).then( function ( text ) {
			vorlage.innerHTML = text;
			vorlage.removeAttribute( 'data-taxmod-src' );
		} ).catch( function () {
			// *Abgelaufen oder nicht erreichbar: die Seite neu laden bringt die Liste wieder.*
			var worte = worteTraeger();

			taxmodSayBad( worte ? worte.getAttribute( 'data-reload-list' ) : '' );
		} ).then( function () {
			var warten = ladende[ schluessel ] || [];

			delete ladende[ schluessel ];
			warten.forEach( function ( weiter ) {
				if ( typeof weiter === 'function' ) {
					weiter();
				}
			} );
		} );

		return false;
	}

	/**
	 * ⚠️ **Ein Teil der Seite, der erst beim Brauchen kommt** (Ladezeit S1/S4) — *der gemeinsame Auswahlbaum, «Used by»: im Halter steht
	 * nur eine Vorlage mit Adresse. Steht sie geladen da, tritt ihr Inhalt an ihre Stelle und es geht weiter (true); sonst wird sie
	 * geholt — derselbe Weg wie ein grosser Satzdialog-Körper — und `danach` läuft, sobald sie da ist. Ein Holweg, nicht zwei.*
	 */
	function spaeterTeil( halter, danach ) {
		var vorlage = halter.querySelector( ':scope > template.taxmod-shared-body' );

		if ( ! vorlage ) {
			return true;
		}

		if ( ! vorlageBereit( vorlage, function () {
			if ( ! vorlage.getAttribute( 'data-taxmod-src' ) && typeof danach === 'function' ) {
				danach();
			}
		} ) ) {
			return false;
		}

		halter.insertBefore( vorlage.content.cloneNode( true ), vorlage );
		halter.removeChild( vorlage );

		return true;
	}

	window.taxmodLaterPart = spaeterTeil;

	// *Ein zugeklappter Block, dessen Inhalt erst beim Öffnen kommt (Ladezeit S4: «Used by»). `toggle` steigt nicht auf, darum im Einfang.*
	document.addEventListener( 'toggle', function ( ereignis ) {
		var block = ereignis.target;

		if ( block instanceof HTMLDetailsElement && block.open ) {
			spaeterTeil( block, function () {
				spaeterTeil( block );
			} );
		}
	}, true );

	function koerperEinsetzen( wurzel, danach ) {
		if ( ! wurzel ) {
			return;
		}

		wurzel.querySelectorAll( '.taxmod-record-stub' ).forEach( function ( platz ) {
			var vorlage = document.querySelector( 'template.taxmod-shared-body[data-taxmod-body="' + platz.getAttribute( 'data-taxmod-body' ) + '"]' );

			if ( ! vorlage ) {
				return;
			}

			// *Nach dem Laden noch einmal einsetzen und dann weitermachen, wo der Aufrufer war — nur dann, sonst liefe «danach» im Kreis.*
			if ( ! vorlageBereit( vorlage, function () {
				koerperEinsetzen( wurzel );

				if ( typeof danach === 'function' ) {
					danach();
				}
			} ) ) {
				return;
			}

			var name   = platz.getAttribute( 'data-taxmod-name' ) || '';
			var form   = platz.getAttribute( 'data-taxmod-form' ) || '';
			var wert   = platz.getAttribute( 'data-taxmod-value' ) || '';
			var teil   = vorlage.content.cloneNode( true );
			var liste  = teil.querySelector( '.taxmod-record-list' );
			var imBaum = wert === '' ? null : teil.querySelector( 'input[type="radio"][value="' + wert + '"]' );

			teil.querySelectorAll( '[id*="{feld}"]' ).forEach( function ( element ) {
				element.id = element.id.replace( '{feld}', name.replace( /[^a-z0-9_-]/gi, '' ) );
			} );

			teil.querySelectorAll( 'input[type="radio"]' ).forEach( function ( knopf ) {
				knopf.name = name;

				if ( form !== '' ) {
					knopf.setAttribute( 'form', form );
				}
			} );

			// *Ein Satzdialog hat rechts die Liste, ein Knotenbaum nicht — dort kommt, was im Platzhalter stand, an den Anfang.*
			liste = liste || teil;

			if ( liste ) {
				var erster = liste.firstChild;

				Array.prototype.slice.call( platz.children ).forEach( function ( eintrag ) {
					var knopf = eintrag.querySelector( 'input[type="radio"]' );

					// *Die Wahl, die auch im Baum steht, bleibt nur dort.*
					if ( imBaum && knopf && knopf.value === wert ) {
						return;
					}

					liste.insertBefore( eintrag, erster );
				} );
			}

			if ( imBaum ) {
				imBaum.checked = true;

				// *Der Ast der Wahl steht offen, wie ohne Teilen.*
				var gruppe = imBaum.closest( '.taxmod-record-group' );
				var knoten = gruppe ? teil.querySelector( '.taxmod-record-node[data-taxmod-group="' + gruppe.getAttribute( 'data-taxmod-group' ) + '"]' ) : null;

				for ( var ast = knoten ? knoten.closest( 'details' ) : null; ast; ast = ast.parentElement ? ast.parentElement.closest( 'details' ) : null ) {
					ast.open = true;
				}
			}

			var gewaehlt = wert === '' ? null : teil.querySelector( '.taxmod-tree-row input[type="radio"][value="' + wert + '"]' );

			var ort = platz.parentNode;

			platz.replaceWith( teil );

			if ( window.taxmodKnotenVorwaehlen && ort instanceof Element ) {
				window.taxmodKnotenVorwaehlen( ort.closest( '.taxmod-chooser' ) || ort );
			}

			// *In einem Knotenbaum den Ast der Wahl aufklappen: jede Zeile darüber mit geringerer Tiefe ist ein Vorfahr.*
			var zeile = gewaehlt ? gewaehlt.closest( '.taxmod-tree-row' ) : null;
			var tiefe = zeile ? parseInt( zeile.getAttribute( 'data-depth' ) || '0', 10 ) : 0;

			for ( var davor = zeile ? zeile.previousElementSibling : null; davor && tiefe > 0; davor = davor.previousElementSibling ) {
				var t = parseInt( davor.getAttribute( 'data-depth' ) || '0', 10 );

				if ( davor.classList.contains( 'taxmod-tree-row' ) && t < tiefe ) {
					var klapper = davor.querySelector( '.taxmod-tree-fold[data-fold="zu"]' );

					if ( klapper ) {
						klapper.click();
					}

					tiefe = t;
				}
			}
		} );
	}

	// *Auch ein Skript, das eine Wahl setzt, ohne dass der Wähler je angefasst wurde («Lagerort für alle», die Vorwahl eines Moduls),
	// braucht den Baum: es ruft dies mit dem Stück und macht in `danach` weiter, wenn ein Körper erst geholt werden musste.*
	window.taxmodPutBodies = koerperEinsetzen;

	[ 'click', 'focusin' ].forEach( function ( art ) {
		document.addEventListener( art, function ( ereignis ) {
			var wahl = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-pick, .taxmod-chooser' ) : null;

			if ( wahl ) {
				koerperEinsetzen( wahl );
			}
		}, true );
	} );

	// ⚠️ **«Jeder Satz unter Model» fragt den Server** (D-958, F3a) — *dort steht kein Baum in der Seite; die Treffer kommen aus einer
	// Suche, ab zwei Zeichen und kurz nach dem letzten Tastendruck, damit nicht jeder Buchstabe eine Anfrage wird.*
	var fernWarten = null;

	// D-1587: *ein Feld mit sehr vielen Sätzen unter seinem Ziel sucht nur dort — der Wähler nennt den Knoten, der Rand prüft ihn.*
	// *Der Träger der Adressen und Worte (D-958): «#taxmod-words» der Seite, sonst der eines Modulformulars (RecordPick::words, D-1587).*
	// Stefan 10.12. (Bezugsquelle › Firma: «Material im Baum wählen», «Nichts gefunden»): *ein Feld mit Ziel (D-1587) sucht über die
	// Adressen des Modellers, nicht über die eines Moduls, dessen «#taxmod-words» nur seine eigenen Sätze kennt (z. B. Material).*
	function worteTraeger( wahl ) {
		var eigene = wahl && wahl.hasAttribute( 'data-under' ) ? document.querySelector( '.taxmod-pick-words[data-record-search]' ) : null;

		return eigene || document.getElementById( 'taxmod-words' ) || document.querySelector( '.taxmod-pick-words[data-record-search]' );
	}

	function unterZiel( wahl ) {
		var unter = wahl ? wahl.getAttribute( 'data-under' ) : '';

		if ( ! unter || ! /^[0-9]+$/.test( unter ) ) {
			return '';
		}

		// *Für welches Feld: der Name seines Auswahlknopfs — der Rand liest daraus Feld, Zeile und Halter für die Vorbelegung (D-1587).*
		var knopf = wahl.querySelector( '.taxmod-record-choices input[type="radio"]' );
		var fuer  = wahl.getAttribute( 'data-for' ) || ( knopf ? knopf.name : '' );

		return '&under=' + unter + ( fuer ? '&for=' + encodeURIComponent( fuer ) : '' );
	}

	// D-1619: *ein Einsatz kann seine eigene Suche mitbringen (z. B. nur Bestand), sonst die der Seite.*
	function sucheVon( wahl ) {
		var worte = worteTraeger( wahl );

		return ( wahl && wahl.getAttribute( 'data-record-search' ) ) || ( worte ? worte.getAttribute( 'data-record-search' ) || '' : '' );
	}

	// D-1590 (3): *die Chips, mit denen der Wähler nach dem Leeren öffnet — Teile des Namens des vorigen Satzes, jeder mit × weg.*
	function chipsVon( wahl ) {
		try {
			var chips = JSON.parse( wahl.getAttribute( 'data-chips' ) || '[]' );

			return Array.isArray( chips ) ? chips : [];
		} catch ( fehler ) {
			return [];
		}
	}

	function chipsZeigen( wahl, feld ) {
		var chips = chipsVon( wahl );
		var leiste = wahl.querySelector( '.taxmod-record-chips' );

		if ( ! chips.length ) {
			if ( leiste ) {
				leiste.hidden = true;
			}

			return;
		}

		if ( ! leiste ) {
			leiste = document.createElement( 'span' );
			leiste.className = 'taxmod-record-chips';
			feld.parentNode.insertBefore( leiste, feld );
		}

		leiste.innerHTML = '';
		leiste.hidden = false;

		chips.forEach( function ( chip, stelle ) {
			leiste.appendChild( chipBauen( wahl, chips, stelle, function () {
				chipsZeigen( wahl, feld );
				fernTreffer( feld, wahl );
				feld.focus();
			} ) );
		} );
	}

	// D-1642: *ein Chip mit Regel ist ein Objekt {field, name, word, rule, base, quantity, part}; ein Wort bleibt ein Wort (D-1590).*
	var VORGABE_ZEICHEN = { equal: '=', at_least: '\u2265', at_most: '\u2264', nearest: '\u2248' };
	var VORGABE_FOLGE   = [ 'equal', 'at_least', 'at_most', 'nearest', 'ignore' ];

	function chipText( chip ) {
		if ( typeof chip !== 'object' || chip === null ) {
			return String( chip );
		}

		var worte = worteTraeger();

		if ( chip.rule === 'ignore' ) {
			return ( chip.name ? chip.name + ' ' : '' ) + ( ( worte && worte.getAttribute( 'data-demand-any' ) ) || '\u2217' );
		}

		return ( chip.name ? chip.name + ' ' : '' ) + ( VORGABE_ZEICHEN[ chip.rule ] || '=' ) + ' ' + chip.word;
	}

	// *Klick: = → ≥ → ≤ → ≈ → beliebig bei einer Menge, sonst = ↔ beliebig.*
	function naechsteRegel( chip ) {
		var folge = chip.quantity ? VORGABE_FOLGE : [ 'equal', 'ignore' ];
		var stelle = folge.indexOf( chip.rule );

		return folge[ ( stelle + 1 ) % folge.length ];
	}

	// *Ein Chip für Schnellsuche und Baumdialog: ein Wort geht mit ×; ein Chip mit Regel wechselt sie beim Klick, × setzt «beliebig».*
	function chipBauen( wahl, chips, stelle, danach ) {
		var chip  = chips[ stelle ];
		var worte = worteTraeger();

		if ( typeof chip !== 'object' || chip === null ) {
			var knopf = document.createElement( 'button' );

			knopf.type = 'button';
			knopf.className = 'button taxmod-record-chip';
			knopf.textContent = chip + ' \u00d7';
			knopf.title = chip;
			knopf.addEventListener( 'click', function () {
				chips.splice( stelle, 1 );
				wahl.setAttribute( 'data-chips', JSON.stringify( chips ) );
				danach();
			} );

			return knopf;
		}

		var huelle = document.createElement( 'span' );
		var regel  = document.createElement( 'button' );
		var weg    = document.createElement( 'button' );
		var setzen = function ( neu ) {
			chips[ stelle ] = Object.assign( {}, chip, { rule: neu } );
			wahl.setAttribute( 'data-chips', JSON.stringify( chips ) );
			danach();
		};

		huelle.className = 'button taxmod-record-chip taxmod-demand-chip' + ( chip.rule !== chip.base ? ' is-changed' : '' );
		huelle.setAttribute( 'data-field', String( chip.field ) );
		huelle.setAttribute( 'data-rule', chip.rule );
		regel.type = 'button';
		regel.className = 'taxmod-demand-rule';
		regel.textContent = chipText( chip );
		regel.title = ( worte && worte.getAttribute( 'data-demand-hint' ) ) || chipText( chip );
		regel.addEventListener( 'click', function () {
			setzen( naechsteRegel( chip ) );
		} );
		weg.type = 'button';
		weg.className = 'taxmod-demand-any';
		weg.textContent = '\u00d7';
		weg.title = ( worte && worte.getAttribute( 'data-demand-any' ) ) || '\u00d7';
		weg.hidden = chip.rule === 'ignore';
		weg.addEventListener( 'click', function () {
			setzen( 'ignore' );
		} );
		huelle.appendChild( regel );
		huelle.appendChild( weg );

		return huelle;
	}

	// *Was die Suche zu den Chips erfährt: Wörter als `chips[]`; Chips mit Regel als Richtsatz und die Regeln, die von der der Kategorie
	// abweichen — gesucht wird dann, was zum Richtsatz passt (fittingKeyValuesOf, D-1642).*
	function chipsAnfrage( wahl ) {
		var chips  = wahl ? chipsVon( wahl ) : [];
		var teile  = [];
		var regeln = false;

		chips.forEach( function ( chip ) {
			if ( typeof chip !== 'object' || chip === null ) {
				teile.push( '&chips[]=' + encodeURIComponent( chip ) );

				return;
			}

			regeln = true;

			if ( chip.rule !== chip.base ) {
				teile.push( '&demands[' + encodeURIComponent( String( chip.field ) ) + ']=' + encodeURIComponent( chip.rule ) );
			}
		} );

		if ( regeln && wahl.getAttribute( 'data-browse-guide' ) ) {
			teile.unshift( '&guide=' + encodeURIComponent( wahl.getAttribute( 'data-browse-guide' ) ) );
		}

		return teile.join( '' );
	}

	// *Der Name des Wählers sagt, wo seine Zeile steht: `…[<Zeile>][<Feld>]` — die Vorgaben gehören derselben Zeile.*
	function vorgabenOrt( wahl ) {
		var knopf = wahl.querySelector( '.taxmod-record-choice input[type="radio"]' );
		var name  = knopf ? knopf.name : '';
		var ende  = name.lastIndexOf( '[' );

		if ( ! knopf || ende < 0 ) {
			return null;
		}

		var zeile  = name.slice( 0, ende );
		var halter = /\[([0-9]+)\]$/.exec( zeile );

		return { name: zeile + '[' + wahl.getAttribute( 'data-browse-demands' ) + ']', form: knopf.getAttribute( 'form' ) || '', holder: halter ? halter[ 1 ] : '' };
	}

	// D-1642: *ein Wähler mit Vorgaben holt beim Öffnen die Kennwerte seines Richtsatzes als Chips, mit den Vorgaben seiner Zeile.*
	function vorgabenLaden( wahl, danach ) {
		var worte = worteTraeger( wahl );
		var ort   = vorgabenOrt( wahl );

		if ( ! wahl.getAttribute( 'data-browse-demands' ) || ! wahl.getAttribute( 'data-browse-guide' ) || wahl.hasAttribute( 'data-demand-fields' ) || ! ort || ! worte || ! worte.getAttribute( 'data-record-demands' ) ) {
			danach();

			return;
		}

		holen( worte.getAttribute( 'data-record-demands' ) + '&guide=' + encodeURIComponent( wahl.getAttribute( 'data-browse-guide' ) )
			+ '&demands=' + encodeURIComponent( wahl.getAttribute( 'data-browse-demands' ) ) + '&holder=' + encodeURIComponent( ort.holder ), function ( antwort ) {
			if ( antwort && Array.isArray( antwort.chips ) && antwort.fields ) {
				wahl.setAttribute( 'data-chips', JSON.stringify( antwort.chips ) );
				wahl.setAttribute( 'data-demand-fields', JSON.stringify( antwort.fields ) );
			}

			danach();
		} );
	}

	// D-1642: *«Übernehmen» schreibt die Vorgaben mit der Wahl in dasselbe Formular — ein Speichern, ein Akt. Gespeichert wird nur, was von
	// der Regel der Kategorie abweicht; ein Chip, der zu ihr zurückkehrt, nimmt seine Vorgabe weg (Rückweg D-1611).*
	function vorgabenSchreiben( wahl ) {
		var felder = null;

		try {
			felder = JSON.parse( wahl.getAttribute( 'data-demand-fields' ) || 'null' );
		} catch ( fehler ) {
			felder = null;
		}

		var ort = vorgabenOrt( wahl );

		if ( ! felder || ! ort ) {
			return;
		}

		var alt = wahl.querySelector( '.taxmod-record-demands' );

		if ( alt ) {
			alt.remove();
		}

		var traeger = document.createElement( 'span' );
		var neu     = 0;

		traeger.className = 'taxmod-record-demands';
		traeger.hidden = true;

		var feld = function ( name, wert ) {
			// *Zeichnet die Zeile ihre Vorgaben selbst, gilt hier die Wahl im Dialog — die gezeichneten Felder gehen nicht mit.*
			document.getElementsByName( name ).forEach( function ( anderes ) {
				anderes.disabled = true;
			} );

			var eingabe = document.createElement( 'input' );

			eingabe.type = 'hidden';
			eingabe.name = name;
			eingabe.value = wert;

			if ( ort.form ) {
				eingabe.setAttribute( 'form', ort.form );
			}

			traeger.appendChild( eingabe );
		};

		chipsVon( wahl ).forEach( function ( chip ) {
			if ( typeof chip !== 'object' || chip === null ) {
				return;
			}

			if ( chip.rule === chip.base ) {
				if ( chip.part ) {
					// *Die gezeichneten Felder der Vorgabe gehen nicht mit — der Teil geht ganz.*
					document.querySelectorAll( '[name]' ).forEach( function ( anderes ) {
						if ( anderes.name.indexOf( ort.name + '[' + chip.part + '][' ) === 0 ) {
							anderes.disabled = true;
						}
					} );
					feld( ort.name + '[' + chip.part + '][_drop]', '1' );
				}

				return;
			}

			var schluessel = chip.part ? String( chip.part ) : 'neu' + ( ++neu );

			feld( ort.name + '[' + schluessel + '][' + felder.field + ']', String( chip.field ) );
			feld( ort.name + '[' + schluessel + '][' + felder.rule + ']', chip.rule );
		} );

		wahl.appendChild( traeger );
	}

	// ⚠️ *Prüftor 29.11. (Live-Check 40): die erste Anfrage der Suche kam mit 503 zurück, die nächste mit 200 — der Server war kurz nicht
	// da, die Suche selbst ist begrenzt (LIMIT, D-958). Ein Lesen ändert nichts, also darf es einmal wiederholt werden: bei einem
	// Serverfehler (5xx) oder ohne Antwort, nach anderthalb Sekunden. Ein 403 oder 404 ist eine Antwort und bleibt eine.*
	function lesenMitWiederholung( adresse, nochmal ) {
		var spaeter = function () {
			return new Promise( function ( weiter ) {
				window.setTimeout( weiter, 1500 );
			} ).then( function () {
				return lesenMitWiederholung( adresse, false );
			} );
		};

		return fetch( adresse, { credentials: 'same-origin' } ).then( function ( antwort ) {
			if ( antwort.ok ) {
				return antwort.json();
			}

			return nochmal && antwort.status >= 500 ? spaeter() : Promise.reject( antwort.status );
		}, function ( fehler ) {
			return nochmal ? spaeter() : Promise.reject( fehler );
		} );
	}

	function fernTreffer( feld, wahl ) {
		var liste  = wahl.querySelector( '.taxmod-record-hits' );
		var worte  = worteTraeger( wahl );
		var quelle = sucheVon( wahl );
		var text   = feld.value.trim();
		var chips  = chipsVon( wahl );

		window.clearTimeout( fernWarten );

		if ( ! liste || ! quelle || ( text.length < 2 && ! chips.length ) ) {
			if ( liste ) {
				liste.innerHTML = '';
				liste.hidden = true;
			}

			return;
		}

		fernWarten = window.setTimeout( function () {
			var mitChips = chipsAnfrage( wahl );

			lesenMitWiederholung( quelle + unterZiel( wahl ) + '&term=' + encodeURIComponent( text ) + mitChips, true ).then( function ( antwort ) {
				// *Inzwischen weitergetippt oder einen Chip weggenommen: diese Antwort gilt nicht mehr.*
				if ( feld.value.trim() !== text || JSON.stringify( chipsVon( wahl ) ) !== JSON.stringify( chips ) ) {
					return;
				}

				liste.innerHTML = '';

				( antwort && antwort.success ? antwort.data : [] ).forEach( function ( eintrag ) {
					var treffer = document.createElement( 'button' );

					treffer.type = 'button';
					treffer.className = 'taxmod-record-hit' + ( eintrag.match ? ' taxmod-record-match' : '' );
					treffer.textContent = eintrag.node ? eintrag.word + ' · ' + eintrag.node : eintrag.word;
					treffer.setAttribute( 'data-taxmod-value', String( eintrag.id ) );
					treffer.setAttribute( 'data-taxmod-word', eintrag.word );

					// *N26 (Plan 2.0): the same function in another logic family — shown, marked, never taken on its own.*
					if ( eintrag.other && worte.getAttribute( 'data-other-family' ) ) {
						var familie = document.createElement( 'span' );

						familie.className = 'taxmod-record-other';
						familie.textContent = worte.getAttribute( 'data-other-family' );
						treffer.appendChild( familie );
					}

					liste.appendChild( treffer );
				} );

				if ( liste.children.length === 0 && worte.getAttribute( 'data-no-hits' ) ) {
					var leer = document.createElement( 'span' );

					leer.className = 'taxmod-record-nohit';
					leer.textContent = worte.getAttribute( 'data-no-hits' );
					liste.appendChild( leer );
				}

				liste.hidden = false;
			} ).catch( function () {
				// *Stefan 01.12.: eine abgelehnte Anfrage sagt, dass sie scheiterte, statt still zu verschwinden.*
				liste.innerHTML = '';

				if ( worte && worte.getAttribute( 'data-failed' ) ) {
					var fehl = document.createElement( 'span' );

					fehl.className = 'taxmod-record-nohit';
					fehl.textContent = worte.getAttribute( 'data-failed' );
					liste.appendChild( fehl );
				}

				liste.hidden = ! liste.firstChild;
			} );
		}, 250 );
	}

	function trefferZeigen( feld ) {
		var wahl  = feld.closest( '.taxmod-record-pick' );

		if ( wahl && wahl.classList.contains( 'taxmod-record-remote' ) ) {
			fernTreffer( feld, wahl );

			return;
		}

		// *Ist die Liste noch nicht geladen (D-898), kommt die Suche nach dem Laden noch einmal.*
		koerperEinsetzen( wahl, function () { trefferZeigen( feld ); } );

		var liste = wahl ? wahl.querySelector( '.taxmod-record-hits' ) : null;

		if ( ! liste ) {
			return;
		}

		var woerter = suchwoerter( feld.value );

		liste.innerHTML = '';

		if ( woerter.length === 0 ) {
			liste.hidden = true;

			return;
		}

		var anzahl = 0;

		wahl.querySelectorAll( '.taxmod-record-choice[data-taxmod-search]' ).forEach( function ( eintrag ) {
			var knopf = eintrag.querySelector( 'input[type="radio"]' );

			if ( anzahl >= 15 || ! knopf || ! passt( eintrag.getAttribute( 'data-taxmod-search' ) || '', woerter ) ) {
				return;
			}

			var treffer = document.createElement( 'button' );

			treffer.type = 'button';
			treffer.className = 'taxmod-record-hit';
			treffer.textContent = eintrag.textContent.trim();
			treffer.setAttribute( 'data-taxmod-value', knopf.value );
			liste.appendChild( treffer );
			anzahl++;
		} );

		liste.hidden = anzahl === 0;
	}

	function trefferNehmen( treffer ) {
		var wahl = treffer.closest( '.taxmod-record-pick' );

		if ( ! wahl ) {
			return;
		}

		var genommen = null;
		var fern     = wahl.classList.contains( 'taxmod-record-remote' );

		// *Ein Treffer der Serversuche hat noch keinen Auswahlknopf in der Seite — er bekommt einen, wie der leere gebaut (D-958).*
		if ( fern && ! wahl.querySelector( '.taxmod-record-choice input[type="radio"][value="' + treffer.getAttribute( 'data-taxmod-value' ) + '"]' ) ) {
			var vorbild = wahl.querySelector( '.taxmod-record-choice input[type="radio"]' );
			var huelle  = document.createElement( 'label' );
			var neu     = vorbild ? vorbild.cloneNode( false ) : null;

			if ( neu ) {
				neu.value = treffer.getAttribute( 'data-taxmod-value' );
				neu.checked = false;
				huelle.className = 'taxmod-record-choice';
				huelle.appendChild( neu );
				wahl.querySelector( '.taxmod-record-choices' ).appendChild( huelle );
			}
		}

		wahl.querySelectorAll( '.taxmod-record-choice input[type="radio"]' ).forEach( function ( knopf ) {
			if ( knopf.value === treffer.getAttribute( 'data-taxmod-value' ) ) {
				knopf.checked = true;
				genommen = knopf;
			}
		} );

		// D-1642: *erst die Vorgaben ins Formular, dann die Wahl melden — ihr Selbstspeichern nimmt beides mit, ein Akt.*
		if ( genommen && wahl.hasAttribute( 'data-demand-fields' ) ) {
			vorgabenSchreiben( wahl );
		}

		// *Eine Wahl aus der Schnellsuche löst kein «change» aus — wer vom Feld abhängt (D-1311), hört auf dieses Ereignis.*
		if ( genommen ) {
			genommen.dispatchEvent( new CustomEvent( 'taxmod-record-picked', { bubbles: true } ) );
		}

		// *Ohne Speichern-Knopf schickt die Wahl aus der Schnellsuche sich selbst (D-860).*
		if ( genommen && autosaveAn( genommen ) ) {
			autosaveSchicken( genommen, true );
		}

		var oeffner = wahl.querySelector( '.taxmod-dialog-open, .taxmod-record-dialog-open' );

		if ( oeffner && fern ) {
			// *Ein Satz ohne Namen zeigt seine Nummer — sonst stand nur der Mülleimer da (D-1488).*
			oeffner.textContent = ( treffer.getAttribute( 'data-taxmod-word' ) || treffer.textContent ).trim() || '#' + treffer.getAttribute( 'data-taxmod-value' );
			oeffner.hidden = false;
			// *Gewählt: Wort und Mülleimer, Suche und Baum treten zurück — wie beim Laden einer gesetzten Referenz (D-851, D-1011).*
			wahl.classList.add( 'taxmod-record-taken' );
			wahl.querySelectorAll( '.taxmod-record-quick, .taxmod-record-browse, .taxmod-record-chips' ).forEach( function ( teil ) {
				teil.hidden = true;
			} );
			wahl.querySelectorAll( '.taxmod-record-clear' ).forEach( function ( teil ) {
				teil.hidden = false;
			} );
		} else if ( oeffner ) {
			oeffner.textContent = treffer.textContent;
			oeffner.className = 'button taxmod-record-dialog-open';
		}

		var feld = wahl.querySelector( '.taxmod-record-quick' );

		if ( feld ) {
			feld.value = '';
		}

		wahl.querySelector( '.taxmod-record-hits' ).hidden = true;
	}

	document.addEventListener( 'input', function ( ereignis ) {
		if ( ereignis.target instanceof HTMLInputElement && ereignis.target.classList.contains( 'taxmod-record-quick' ) ) {
			trefferZeigen( ereignis.target );
		}
	} );

	// ⚠️ **Ein Satz im Dialog gewählt: er steht im Öffner, und der Dialog geht zu** (D-803) — *sein Befund: «if you select a leave it closes
	// but does not select the leave for the item at least it does not show up». Der Auswahlknopf war gesetzt, aber nichts zeigte ihn;
	// gespeichert wird er weiter mit der Seite.*
	document.addEventListener( 'change', function ( ereignis ) {
		var knopf = ereignis.target;

		if ( ! ( knopf instanceof HTMLInputElement ) || knopf.type !== 'radio' || ! knopf.closest( '.taxmod-record-tree' ) ) {
			return;
		}

		var wahl    = knopf.closest( '.taxmod-record-pick' ) || knopf.closest( '.taxmod-chooser' );
		var eintrag = knopf.closest( '.taxmod-record-choice' );
		var oeffner = wahl ? wahl.querySelector( '.taxmod-dialog-open, .taxmod-record-dialog-open' ) : null;
		var kopf    = wahl ? wahl.querySelector( '.taxmod-chooser-current' ) : null;
		var wort    = eintrag ? eintrag.textContent.trim() : '';

		if ( oeffner ) {
			oeffner.textContent = wort === '' ? '—' : wort;
			oeffner.className = 'button taxmod-record-dialog-open';
		}

		if ( kopf ) {
			kopf.textContent = wort === '' ? '—' : wort;
		}

		window.taxmodWahlZeigen( knopf.closest( '.taxmod-record-pick' ) );

		// ⚠️ *Der Dialog bleibt offen — geschlossen wird nur über «OK», «Abbrechen» oder das ✕ (D-804). «Abbrechen» nimmt die Wahl zurück.*
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var treffer = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-hit' ) : null;

		if ( treffer ) {
			ereignis.preventDefault();
			trefferNehmen( treffer );
		}
	} );

	document.addEventListener( 'keydown', function ( ereignis ) {
		var feld = ereignis.target;

		if ( ereignis.key !== 'Enter' || ! ( feld instanceof HTMLInputElement ) || ! feld.classList.contains( 'taxmod-record-quick' ) ) {
			return;
		}

		ereignis.preventDefault();

		var erster = feld.closest( '.taxmod-record-pick' ).querySelector( '.taxmod-record-hit' );

		if ( erster ) {
			trefferNehmen( erster );
		}
	} );

	// ⚠️ *Das eine Auswahlfeld (D-380): ohne Eintrag gesperrt und ausgegraut, der «+» daneben mit — auch nachdem das Skript Einträge
	// herausgenommen oder zurückgelegt hat.*
	function auswahlZustand( auswahl ) {
		if ( ! auswahl ) {
			return;
		}

		var frei  = Array.prototype.some.call( auswahl.options, function ( eintrag ) { return eintrag.value !== ''; } );
		var knopf = auswahl.parentElement ? auswahl.parentElement.querySelector( '.taxmod-list-add, .taxmod-addon-add' ) : null;

		auswahl.disabled    = ! frei;
		auswahl.style.opacity = frei ? '' : '.55';

		if ( knopf ) {
			knopf.disabled      = ! frei;
			knopf.style.opacity = frei ? '' : '.35';
		}
	}

	// ⚠️ **Die Werteliste eines mehrfachen Feldes** (D-842) — sein Wort: «darstellungsform für multiple ordered lists mit aktivierung die
	// sollten wir auch für den renderer verwenden». *Dieselbe Liste wie in den Einstellungen, nur dass ein Wert selbst das Mitglied ist:
	// Hinzufügen legt eine Zeile mit dem Wert als verborgenem Eintrag an, der Mülleimer nimmt die Zeile ganz heraus. Die Reihenfolge der
	// Zeilen ist die gespeicherte.*
	function wertZeileAnlegen( waehler, wert, wort ) {
		var liste  = waehler.querySelector( '.taxmod-switch-cascade' );
		var quelle = waehler.querySelector( '[data-taxmod-name]' );

		if ( ! liste || ! quelle ) {
			return;
		}

		var zeile    = document.createElement( 'li' );
		var mitglied = document.createElement( 'input' );
		var name     = document.createElement( 'span' );

		zeile.className = 'taxmod-switch-chosen';
		zeile.setAttribute( 'data-taxmod-id', wert );
		mitglied.type = 'hidden';
		mitglied.className = 'taxmod-switch-member';
		mitglied.name = quelle.getAttribute( 'data-taxmod-name' );
		mitglied.value = wert;


		if ( liste.querySelector( 'input[form]' ) ) {
			mitglied.setAttribute( 'form', liste.querySelector( 'input[form]' ).getAttribute( 'form' ) );
		} else if ( quelle.getAttribute( 'form' ) ) {
			mitglied.setAttribute( 'form', quelle.getAttribute( 'form' ) );
		}

		name.className = 'taxmod-switch-name';
		name.textContent = wort;
		zeile.appendChild( mitglied );
		zeile.appendChild( name );
		zeile.appendChild( document.createTextNode( ' ' ) );

		[ [ 'taxmod-list-move', 'up', 'arrow-up-alt2', '#1d2327' ], [ 'taxmod-list-move', 'down', 'arrow-down-alt2', '#1d2327' ], [ 'taxmod-list-remove', '', 'trash', '#b32d2e' ] ].forEach( function ( art ) {
			var knopf = document.createElement( 'button' );
			var bild  = document.createElement( 'span' );

			knopf.type = 'button';
			knopf.className = 'button taxmod-icon-button ' + art[ 0 ];
			knopf.style.color = art[ 3 ];

			if ( art[ 1 ] ) {
				knopf.setAttribute( 'data-taxmod-move', art[ 1 ] );
			}

			bild.className = 'taxmod-icon dashicons dashicons-' + art[ 2 ];
			bild.setAttribute( 'aria-hidden', 'true' );
			knopf.title = wort;
			knopf.appendChild( bild );
			zeile.appendChild( knopf );
		} );

		liste.appendChild( zeile );
		wertPfeileSetzen( liste );
		listeGeaendert( liste );
	}

	// ⚠️ **Das erste Bild ist das Titelbild** (D-1205) — sein Wort: «verschieben der bilder muss dann mögich sein». *Jede Zeile einer
	// Bildliste bekommt einen Stern; er setzt sie an Platz 1. Gespeichert wird die Reihenfolge der Zeilen, wie bei den Pfeilen.*
	function titelSterne( liste ) {
		var waehler = liste.closest( '[data-taxmod-pictures]' );
		var worte   = window.taxmodPictureWords || { title: 'Make title picture', is: 'Title picture' };

		if ( ! waehler ) {
			return;
		}

		liste.querySelectorAll( 'li.taxmod-switch-chosen' ).forEach( function ( eintrag, stelle ) {
			var stern = eintrag.querySelector( '.taxmod-title-picture' );

			if ( ! stern ) {
				var bild = document.createElement( 'span' );

				stern = document.createElement( 'button' );
				stern.type = 'button';
				stern.className = 'button taxmod-icon-button taxmod-title-picture';
				bild.className = 'taxmod-icon dashicons';
				bild.setAttribute( 'aria-hidden', 'true' );
				stern.appendChild( bild );
				eintrag.insertBefore( stern, eintrag.querySelector( '.taxmod-list-move' ) );
			}

			stern.disabled = stelle === 0;
			stern.title = stelle === 0 ? worte.is : worte.title;
			stern.setAttribute( 'aria-label', stern.title );
			stern.firstChild.className = 'taxmod-icon dashicons dashicons-' + ( stelle === 0 ? 'star-filled' : 'star-empty' );
		} );
	}

	function alleTitelSterne() {
		document.querySelectorAll( '[data-taxmod-pictures] .taxmod-switch-cascade' ).forEach( titelSterne );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', alleTitelSterne );
	} else {
		alleTitelSterne();
	}

	// F30 (Stefan 17.12.2026: «Bilder ändern löst kein Speichern aus»): Pfeile, Stern, «+» und Mülleimer einer Werteliste ändern nur
	// verborgene Felder oder Zeilen — kein Ereignis, also blieb «Speichern» grau und die Änderung ging beim Verlassen verloren. Ein
	// «change» an einem Feld der Liste meldet sie wie eine Eingabe (save-state.js).
	function listeGeaendert( liste ) {
		var waehler = liste ? liste.closest( '.taxmod-switch-picker' ) : null;
		var melder  = ( liste && liste.querySelector( 'li:not([hidden]) input' ) )
			|| ( waehler && waehler.querySelector( '.taxmod-value-candidates, .taxmod-value-new, .taxmod-switch-candidates, input' ) );

		if ( melder ) {
			melder.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	function wertPfeileSetzen( liste ) {
		var gewaehlte = liste.querySelectorAll( 'li.taxmod-switch-chosen' );

		titelSterne( liste );

		gewaehlte.forEach( function ( eintrag, stelle ) {
			eintrag.querySelectorAll( '.taxmod-list-move' ).forEach( function ( pfeil ) {
				var gesperrt = pfeil.getAttribute( 'data-taxmod-move' ) === 'up' ? stelle === 0 : stelle === gewaehlte.length - 1;

				pfeil.disabled = gesperrt;
				pfeil.style.opacity = gesperrt ? '.35' : '';
			} );
		} );
	}

	function wertHinzufuegen( waehler ) {
		var auswahl = waehler.querySelector( '.taxmod-value-candidates' );
		var neu     = waehler.querySelector( '.taxmod-value-new' );

		if ( auswahl ) {
			var eintrag = auswahl.options[ auswahl.selectedIndex ];

			if ( ! eintrag || eintrag.value === '' ) {
				return;
			}

			wertZeileAnlegen( waehler, eintrag.value, eintrag.textContent );
			eintrag.remove();
			auswahl.value = '';
			auswahlZustand( auswahl );

			return;
		}

		if ( neu && neu.value.trim() !== '' ) {
			wertZeileAnlegen( waehler, neu.value.trim(), neu.value.trim() );
			neu.value = '';
			neu.focus();
		}
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var ziel    = ereignis.target instanceof Element ? ereignis.target : null;
		var knopf   = ziel ? ziel.closest( '.taxmod-list-add, .taxmod-list-remove' ) : null;
		var waehler = knopf ? knopf.closest( '.taxmod-value-picker' ) : null;

		if ( ! waehler ) {
			return;
		}

		// *Die Schalterliste der Einstellungen hört auf dieselben Knöpfe; hier endet der Klick.*
		ereignis.preventDefault();
		ereignis.stopImmediatePropagation();

		if ( knopf.classList.contains( 'taxmod-list-add' ) ) {
			wertHinzufuegen( waehler );

			return;
		}

		var zeile   = knopf.closest( 'li' );
		var auswahl = waehler.querySelector( '.taxmod-value-candidates' );

		if ( ! zeile ) {
			return;
		}

		if ( auswahl ) {
			var zurueck = document.createElement( 'option' );

			zurueck.value = zeile.getAttribute( 'data-taxmod-id' ) || '';
			zurueck.textContent = ( zeile.querySelector( '.taxmod-switch-name' ) || zeile ).textContent;
			auswahl.appendChild( zurueck );
			auswahlZustand( auswahl );
		}

		var liste = zeile.parentElement;

		zeile.remove();
		wertPfeileSetzen( liste );
		listeGeaendert( liste );
	}, true );

	// ⚠️ **Mehrfache Verweise als Zeilen** (D-859) — sein Wort: «ja bitte folge deinen vorschlag für mehrfach verweise». *«+» setzt unter die
	// Zeile eine leere; der Mülleimer nimmt die Zeile weg (die letzte wird nur geleert). Danach meldet eine Auswahl die Änderung, damit das
	// automatische Speichern (D-854) sie sieht.*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-ref-add, .taxmod-ref-remove' ) : null;
		var zeile = knopf ? knopf.closest( '.taxmod-ref-row' ) : null;

		if ( ! zeile ) {
			return;
		}

		ereignis.preventDefault();

		var tabelle = zeile.parentElement;

		if ( knopf.classList.contains( 'taxmod-ref-add' ) ) {
			var neu   = zeile.cloneNode( true );
			var wahl  = neu.querySelector( 'select' );

			if ( wahl ) {
				wahl.value = '';
			}

			zeile.after( neu );

			if ( wahl ) {
				wahl.focus();
			}

			return;
		}

		var uebrig = tabelle ? tabelle.querySelectorAll( '.taxmod-ref-row' ).length : 0;
		var melder = null;

		if ( uebrig > 1 ) {
			zeile.remove();
			melder = tabelle.querySelector( '.taxmod-ref-row select' );
		} else {
			melder = zeile.querySelector( 'select' );

			if ( melder ) {
				melder.value = '';
			}
		}

		if ( melder ) {
			melder.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );

	// ⚠️ **Der Satzdialog an mehrfachen Verweisen** (D-1078) — *«OK» setzt jeden Haken als Zeile ein: zuerst in leere Zeilen, dann darunter
	// angehängt; was schon steht, kommt nicht doppelt. Danach sind die Haken leer, der Dialog zu, und eine Auswahl meldet die Änderung (D-854).*
	document.addEventListener( 'click', function ( ereignis ) {
		var abbruch = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-ref-field .taxmod-dialog-cancel' ) : null;

		if ( abbruch ) {
			abbruch.closest( '.taxmod-ref-field' ).querySelectorAll( '.taxmod-ref-check:checked' ).forEach( function ( haken ) {
				haken.checked = false;
			} );
		}
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-ref-take' ) : null;
		var feld  = knopf ? knopf.closest( '.taxmod-ref-field' ) : null;
		var tabelle = feld ? feld.querySelector( '.taxmod-ref-rows tbody' ) : null;

		if ( ! tabelle ) {
			return;
		}

		ereignis.preventDefault();

		var melder = null;

		feld.querySelectorAll( '.taxmod-ref-check:checked' ).forEach( function ( haken ) {
			var wert   = haken.value;
			var zeilen = Array.prototype.slice.call( tabelle.querySelectorAll( '.taxmod-ref-row' ) );
			var steht  = zeilen.some( function ( zeile ) {
				var wahl = zeile.querySelector( 'select' );

				return wahl && wahl.value === wert;
			} );

			haken.checked = false;

			if ( steht || zeilen.length === 0 ) {
				return;
			}

			var frei = zeilen.filter( function ( zeile ) {
				var wahl = zeile.querySelector( 'select' );

				return wahl && wahl.value === '';
			} )[ 0 ];

			if ( ! frei ) {
				frei = zeilen[ zeilen.length - 1 ].cloneNode( true );
				zeilen[ zeilen.length - 1 ].after( frei );
			}

			var wahl = frei.querySelector( 'select' );

			if ( ! wahl ) {
				return;
			}

			if ( ! wahl.querySelector( 'option[value="' + wert + '"]' ) ) {
				var neu = document.createElement( 'option' );

				neu.value       = wert;
				neu.textContent = ( haken.parentElement ? haken.parentElement.textContent : wert ).trim();
				wahl.appendChild( neu );
			}

			wahl.value = wert;
			melder     = wahl;
		} );

		var schalter = feld.querySelector( '.taxmod-dialog-switch' );

		if ( schalter ) {
			schalter.checked = false;
		}

		if ( melder ) {
			melder.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );

	// ⚠️ **Die Zusatzfunktionen einer Stelle** (D-845). *Dieselbe Liste; ein neues Glied kommt aus der Vorlage seiner Funktion, mit einer
	// eigenen Nummer in der Adresse. Der Mülleimer nimmt das Glied heraus; gespeichert wird mit der Seite, in der Reihenfolge der Liste.*
	var addonZaehler = 0;

	document.addEventListener( 'click', function ( ereignis ) {
		var ziel    = ereignis.target instanceof Element ? ereignis.target : null;
		var knopf   = ziel ? ziel.closest( '.taxmod-addon-add, .taxmod-list-remove' ) : null;
		var waehler = knopf ? knopf.closest( '.taxmod-addon-picker' ) : null;

		if ( ! waehler ) {
			return;
		}

		ereignis.preventDefault();
		ereignis.stopImmediatePropagation();

		var liste = waehler.querySelector( '.taxmod-switch-cascade' );

		if ( knopf.classList.contains( 'taxmod-list-remove' ) ) {
			var weg = knopf.closest( 'li' );

			if ( weg ) {
				weg.remove();
				wertPfeileSetzen( liste );
			}

			return;
		}

		var auswahl = waehler.querySelector( '.taxmod-addon-candidates' );
		var name    = auswahl ? auswahl.value : '';
		var vorlage = null;

		waehler.querySelectorAll( 'template.taxmod-addon-template' ).forEach( function ( eine ) {
			if ( eine.getAttribute( 'data-taxmod-addon' ) === name ) {
				vorlage = eine;
			}
		} );

		if ( ! vorlage || ! liste ) {
			return;
		}

		addonZaehler++;

		var glied = 'n' + Date.now() + '_' + addonZaehler;
		var halter = document.createElement( 'div' );

		halter.innerHTML = vorlage.innerHTML.split( '__glied__' ).join( glied );
		halter.querySelectorAll( '[data-taxmod-name]' ).forEach( function ( feld ) {
			feld.setAttribute( 'name', feld.getAttribute( 'data-taxmod-name' ) );
			feld.removeAttribute( 'data-taxmod-name' );
		} );

		while ( halter.firstElementChild ) {
			liste.appendChild( halter.firstElementChild );
		}

		auswahl.value = '';
		auswahlZustand( auswahl );
		wertPfeileSetzen( liste );
	}, true );

	// ⚠️ **Automatisch speichern** (D-854) — *sein Wort: «wir sollten dafür einen umschalter in der config machen, autosave und ihn
	// anschalten. es ist aber nicht immer das feld bei checkboxen kann es auch beim verlassen der gruppe sein».* Ein Textfeld schickt beim
	// Verlassen, ein Haken oder eine Wahl erst, wenn der Fokus die Gruppe verlässt — so reisen mehrere Haken zusammen. Was in einem Dialog
	// steht, wartet auf «OK», und die Suchfelder schicken nie.
	var autosaveWartet = null;

	function autosaveAn( teil ) {
		var seite = teil.closest( '[data-taxmod-autosave]' );
		var art   = seite ? seite.getAttribute( 'data-taxmod-autosave' ) : '';

		return art === 'on' || art === 'act';
	}

	// *Stefan 21.12. «sofort speichern ist eine Eigenschaft des Formulars; der Schalter sendet nur das Event»: `act` speichert sofort wie
	// `on`, aber als gewöhnlicher Akt der Seite (requestSubmit → live.js tauscht die Antwort ein) — für Logistik-Formulare, deren Rand
	// keinen stillen Satz antwortet, sondern umleitet.*
	function autosaveAlsAkt( teil ) {
		var seite = teil.closest( '[data-taxmod-autosave]' );

		return !! seite && seite.getAttribute( 'data-taxmod-autosave' ) === 'act';
	}

	function autosaveGruppe( feld ) {
		return feld.closest( '.taxmod-switch-picker, .taxmod-addon-picker, .taxmod-settings-switches, .taxmod-setting-band, fieldset, li, tr' );
	}

	// *`neuZeichnen`: eine Satzwahl (Schnellsuche, Dialog, Mülleimer am Verweis) baut die Seite weiter neu auf — was ein Verweis nach sich
	// zieht, zeichnet nur der Rand (D-1089).*
	function autosaveSchicken( feld, neuZeichnen ) {
		var formular = feld.form || feld.closest( 'form' );

		if ( ! formular ) {
			return;
		}

		if ( autosaveWartet ) {
			window.clearTimeout( autosaveWartet );
		}

		autosaveWartet = window.setTimeout( function () {
			autosaveWartet = null;

			// *Der Knopf, mit dem sonst gespeichert würde — auch wenn er ausserhalb des Formulars steht (`form="…"`) und verborgen ist (D-860).*
			var knoepfe = Array.prototype.filter.call( formular.elements, function ( el ) {
				return el.name === 'do' && ( el.type === 'submit' || el.tagName === 'BUTTON' );
			} );
			var knopf = knoepfe.filter( function ( el ) { return el.classList.contains( 'taxmod-save' ); } )[ 0 ] || knoepfe[ 0 ] || null;

			if ( neuZeichnen || autosaveAlsAkt( feld ) || ! hintergrundSpeichern( formular, knopf ) ) {
				if ( formular.requestSubmit ) {
					formular.requestSubmit( knopf || undefined );
				} else {
					formular.submit();
				}
			}
		}, 150 );
	}

	// ⚠️ **Gespeichert wird im Hintergrund, die Seite bleibt stehen** (D-1089) — *sein Befund: «bei jeder eingabe speichert er erst lange
	// wenn man dann neue information eingibt werden diese gelöscht weil die seite neu geladen wird». Das Formular wurde abgeschickt, der Rand
	// leitete um, und die ganze Seite baute sich neu — mit allem, was inzwischen getippt war, verloren.* Jetzt geht dasselbe Formular mit
	// demselben Knopf per `fetch`; der Rand antwortet mit einem Satz statt einer neuen Seite. Neu geladen wird nur, wenn er eine Adresse nennt
	// (ein Akt, der den Aufbau ändert). Es läuft immer nur ein Speichern; was währenddessen dazukommt, geht danach als eines hinterher.
	var speichertGerade = false;
	var speichernDanach = null;

	function hintergrundSpeichern( formular, knopf ) {
		if ( typeof window.fetch !== 'function' || typeof window.FormData !== 'function' || ( formular.method || '' ).toLowerCase() !== 'post' ) {
			return false;
		}

		if ( speichertGerade ) {
			speichernDanach = { formular: formular, knopf: knopf };

			return true;
		}

		var daten = new window.FormData( formular );

		if ( knopf && knopf.name ) {
			daten.append( knopf.name, knopf.value );
		}

		daten.append( 'taxmod_quiet', '1' );
		speichertGerade = true;

		// *The form's action property is the field named «action» when the form carries one (admin-post) — read the attribute.*
		window.fetch( new URL( formular.getAttribute( 'action' ) || '', window.location.href ).href, { method: 'POST', body: daten, credentials: 'same-origin' } )
			.then( function ( antwort ) {
				var art = antwort.headers.get( 'Content-Type' ) || '';

				// *Ein Rand, der das Stille Speichern nicht kennt, leitet weiter wie bisher: dann dorthin, wie vorher.*
				if ( art.indexOf( 'application/json' ) === -1 ) {
					if ( antwort.ok && antwort.redirected ) {
						speichernDanach = null;
						speichertGerade = false;
						window.location.href = antwort.url;

						return null;
					}

					throw new Error( 'speichern' );
				}

				return antwort.json();
			} )
			.then( function ( ergebnis ) {
				if ( ! ergebnis ) {
					return;
				}

				if ( ergebnis.goto ) {
					speichernDanach = null;
					speichertGerade = false;
					window.location.href = ergebnis.goto;

					return;
				}

				// *D-1148: the versions after this save — the next autosave carries them, or it would collide with itself.*
				if ( ergebnis.versions ) {
					Array.prototype.forEach.call(
						document.querySelectorAll( 'input[name="taxmod_record_versions"]' ),
						function ( feld ) {
							if ( feld.form === formular || formular.contains( feld ) ) {
								feld.value = ergebnis.versions;
							}
						}
					);
				}

				meldung( ergebnis.message || '', !! ergebnis.ok );

				// D-1408: the page behind a dialog learns that something was saved (assets/live.js brings it up to date).
				if ( ergebnis.ok ) {
					formular.dispatchEvent( new CustomEvent( 'taxmod:saved', { bubbles: true, detail: { form: formular } } ) );
				}
			} )
			.catch( function () {
				var worte = worteTraeger();

				meldung( worte ? worte.getAttribute( 'data-save-failed' ) || '' : '', false );
			} )
			.then( function () {
				speichertGerade = false;

				if ( speichernDanach ) {
					var naechstes = speichernDanach;

					speichernDanach = null;
					hintergrundSpeichern( naechstes.formular, naechstes.knopf );
				}
			} );

		return true;
	}

	// *Dieselbe Meldung wie nach einem Akt mit neuer Seite (`taxmod-toast`), nur vom Skript gesetzt.*
	function meldung( text, gut ) {
		if ( text === '' ) {
			return;
		}

		// D-1203: where the page has the message field beside its heading, the message goes there.
		if ( window.taxmodMessage && document.querySelector( '.taxmod-messages' ) ) {
			window.taxmodMessage( text, gut ? 'ok' : 'bad' );

			return;
		}

		var alt = document.querySelectorAll( '.taxmod-toast' );

		for ( var i = 0; i < alt.length; i++ ) {
			alt[ i ].parentNode.removeChild( alt[ i ] );
		}

		var toast = document.createElement( 'div' );

		toast.className = 'taxmod-toast ' + ( gut ? 'taxmod-toast-ok' : 'taxmod-toast-bad' );
		toast.setAttribute( 'role', 'status' );
		toast.textContent = text;
		document.body.appendChild( toast );
	}

	// ⚠️ *Wer die Seite verlässt, während noch gespeichert wird, wird gefragt — sonst ginge die letzte Eingabe unterwegs verloren.*
	window.addEventListener( 'beforeunload', function ( ereignis ) {
		if ( speichertGerade || speichernDanach || autosaveWartet ) {
			ereignis.preventDefault();
			ereignis.returnValue = '';
		}
	} );

	function autosaveMeint( feld ) {
		if ( ! ( feld instanceof HTMLInputElement || feld instanceof HTMLSelectElement || feld instanceof HTMLTextAreaElement ) ) {
			return false;
		}

		if ( feld.disabled || feld.type === 'search' || feld.type === 'file' || feld.type === 'hidden' || feld.name === '' ) {
			return false;
		}

		// *In einem Dialog entscheidet «OK»; Baumfilter und Schnellsuche schicken ihre eigenen Wege.*
		if ( feld.closest( '.taxmod-dialog, .taxmod-tree-searchform' ) || feld.classList.contains( 'taxmod-tree-filter' ) ) {
			return false;
		}

		// ⚠️ *Eine Einstellungswahl schickt ihr eigener Weg sofort ab (oben, «Einstellungswechsel gleich übernehmen»). Schickte das Autospeichern
		// sie 150 ms später noch einmal, kämen zwei Speichern in derselben Sekunde an — gemessen an `PC-Konfigurationen`: zweimal `table` an
		// Stelle 1, und das spätere «form» ersetzte nur die erste (D-904).*
		if ( feld.matches( '.taxmod-setting-value select, .taxmod-setting-value input[type="checkbox"]' ) ) {
			return false;
		}

		return autosaveAn( feld );
	}

	document.addEventListener( 'change', function ( ereignis ) {
		var feld = ereignis.target;

		if ( ! autosaveMeint( feld ) ) {
			return;
		}

		// *Haken und Auswahlknöpfe warten auf das Verlassen ihrer Gruppe — ein Schalter (ToggleMarkup) ist eine Entscheidung für sich und
		// geht sofort (Stefan 21.12.).*
		if ( ( feld.type === 'checkbox' || feld.type === 'radio' ) && ! feld.classList.contains( 'taxmod-toggle-input' ) ) {
			return;
		}

		autosaveSchicken( feld );
	} );

	// ⚠️ *Ohne Speichern-Knopf (D-860) muss auch eine Wahl im Dialog ankommen: sie wird gemerkt und beim Schliessen mit «OK» geschickt;
	// «Abbrechen» und das ✕ vergessen sie — die Seite legt dann die alte Wahl zurück.*
	var dialogWahl = null;

	document.addEventListener( 'change', function ( ereignis ) {
		var feld = ereignis.target;

		if ( feld instanceof HTMLInputElement && ( feld.type === 'radio' || feld.type === 'checkbox' ) && feld.name !== ''
			&& feld.closest( '.taxmod-dialog' ) && ! feld.classList.contains( 'taxmod-dialog-switch' ) && autosaveAn( feld ) ) {
			dialogWahl = feld;
		}

		if ( feld instanceof HTMLInputElement && feld.classList.contains( 'taxmod-dialog-switch' ) && ! feld.checked && dialogWahl ) {
			var gewaehlt = dialogWahl;

			dialogWahl = null;
			autosaveSchicken( gewaehlt, true );
		}
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		if ( ereignis.target instanceof Element && ereignis.target.closest( '.taxmod-dialog-cancel' ) ) {
			dialogWahl = null;
		}
	}, true );

	document.addEventListener( 'focusout', function ( ereignis ) {
		var feld = ereignis.target;

		if ( ! autosaveMeint( feld ) || ( feld.type !== 'checkbox' && feld.type !== 'radio' ) || feld.classList.contains( 'taxmod-toggle-input' ) ) {
			return;
		}

		var gruppe = autosaveGruppe( feld );

		window.setTimeout( function () {
			var jetzt = document.activeElement;

			if ( gruppe && jetzt && gruppe.contains( jetzt ) ) {
				return;
			}

			autosaveSchicken( feld );
		}, 0 );
	} );

	// ⚠️ **Der Linkdialog von WordPress** (D-857) — sein Wort: «ja bau den wp linkdialog ein». *Der Dialog schreibt seinen Link als
	// `<a href="…">Text</a>` in ein verborgenes Textfeld; beim Schliessen liest dieses Skript daraus Adresse und Linktext und trägt sie in
	// das Adressfeld und das Beschriftungsfeld der Zeile ein. Abbrechen lässt das Textfeld leer — dann bleibt alles, wie es war. Die
	// Felder melden die Änderung, damit auch das automatische Speichern (D-854) sie sieht.*
	var linkZiel = null;

	// *Die Felder, die ein Medienknopf füllt: über die Namen am Knopf (D-858 — die Knöpfe stehen rechts, nicht mehr im Feld), sonst das Feld
	// daneben.*
	function medienFelder( knopf ) {
		var suche = function ( name ) {
			return name ? document.querySelector( '[name="' + name.replace( /"/g, '\\"' ) + '"]' ) : null;
		};
		var adresse = suche( knopf.getAttribute( 'data-taxmod-address' ) || '' );

		if ( ! adresse ) {
			var umfeld = knopf.closest( '.taxmod-media-input, .taxmod-switch-add' );

			adresse = umfeld ? umfeld.querySelector( 'input[type="text"]' ) : null;
		}

		return { adresse: adresse, titel: suche( knopf.getAttribute( 'data-taxmod-caption' ) || '' ) };
	}

	function medienEintragen( ziel, adresse, titel ) {
		ziel.adresse.value = adresse;
		ziel.adresse.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		if ( ziel.titel && titel ) {
			ziel.titel.value = titel;
			ziel.titel.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	// ⚠️ **Die Mediathek** (D-858) — sein Wort: «für datei sollte die mediathek geöffnet werden». *Gewählt wird eine Datei; ihre Adresse kommt
	// ins Adressfeld, ihr Titel ins Beschriftungsfeld, wenn dort noch nichts steht.*
	// ⚠️ *Seit D-865 kommt statt der Adresse die Id: «media:4711». Sein Wort: «id» — die Adresse hängt am Rechner, die Id nicht.*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-media-library' ) : null;

		if ( ! knopf || ! window.wp || ! window.wp.media ) {
			return;
		}

		ereignis.preventDefault();

		var ziel = medienFelder( knopf );

		if ( ! ziel.adresse ) {
			return;
		}

		// ⚠️ *Am mehrfachen Medienfeld wählt die Mediathek mehrere Dateien auf einmal (D-1077) — sein Wort: «mehfach auswahl bei bilder
		// hinzufügen». Jede gewählte Datei wird eine eigene Zeile, wie nach «+»; das einfache Feld bleibt bei einer.*
		var waehler = knopf.hasAttribute( 'data-taxmod-address' ) ? null : knopf.closest( '.taxmod-value-picker' );
		var rahmen  = window.wp.media( { title: knopf.getAttribute( 'title' ) || '', multiple: waehler ? 'add' : false } );

		// Picture upload (Stefan 2026-12-28): picture-upload.js gives the frame the texts the mask composed.
		knopf.dispatchEvent( new CustomEvent( 'taxmod-media-frame', { bubbles: true, detail: { frame: rahmen } } ) );

		rahmen.on( 'select', function () {
			if ( waehler ) {
				rahmen.state().get( 'selection' ).each( function ( eintrag ) {
					var gewaehlt = eintrag.toJSON();

					if ( gewaehlt.id ) {
						wertZeileAnlegen( waehler, 'media:' + gewaehlt.id, gewaehlt.title || gewaehlt.filename || ( 'media:' + gewaehlt.id ) );
					}
				} );
				ziel.adresse.value = '';
				ziel.adresse.dispatchEvent( new Event( 'change', { bubbles: true } ) );

				return;
			}

			var datei = rahmen.state().get( 'selection' ).first().toJSON();

			medienEintragen( ziel, datei.id ? 'media:' + datei.id : ( datei.url || '' ), ziel.titel && ziel.titel.value.trim() !== '' ? '' : ( datei.title || '' ) );
		} );

		rahmen.open();
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf  = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-media-wplink' ) : null;
		var ablage = document.getElementById( 'taxmod-wplink-target' );

		if ( ! knopf || ! ablage || ! window.wpLink ) {
			return;
		}

		var ziel    = medienFelder( knopf );
		var adresse = ziel.adresse;
		var titel   = ziel.titel;

		if ( ! adresse ) {
			return;
		}

		ereignis.preventDefault();

		linkZiel = ziel;
		ablage.value = '';
		window.wpLink.open( 'taxmod-wplink-target', adresse.value, titel ? titel.value : '' );

		// *«In neuem Tab öffnen» folgt der Einstellung des Feldes (D-858), Vorgabe an.*
		var neuerTab = document.getElementById( 'wp-link-target' );

		if ( neuerTab ) {
			neuerTab.checked = knopf.getAttribute( 'data-taxmod-newtab' ) !== '0';
		}

		// *Ohne Editor setzt der Dialog die Adresse nicht selbst vor — gemessen: das Feld blieb leer, und ohne Adresse schreibt er nichts.*
		var dialogAdresse = document.getElementById( 'wp-link-url' );

		if ( dialogAdresse && adresse.value !== '' ) {
			dialogAdresse.value = adresse.value;
		}
	} );

	if ( window.jQuery ) {
		// ⚠️ *D-1413: die Suche des Dialogs fragt als Taxmod-Seite — dann findet sie auch Entwürfe, nur im Titel, mit Status.*
		window.jQuery.ajaxPrefilter( function ( optionen ) {
			if ( typeof optionen.data === 'string' && optionen.data.indexOf( 'action=wp-link-ajax' ) !== -1 && document.getElementById( 'taxmod-wplink-target' ) ) {
				optionen.data += '&taxmod_link=1';
			}
		} );

		window.jQuery( document ).on( 'wplink-close', function () {
			var ablage = document.getElementById( 'taxmod-wplink-target' );
			var ziel   = linkZiel;

			linkZiel = null;

			if ( ! ablage || ! ziel || ablage.value.trim() === '' ) {
				return;
			}

			var gelesen = new DOMParser().parseFromString( ablage.value, 'text/html' ).querySelector( 'a' );

			ablage.value = '';

			if ( ! gelesen ) {
				return;
			}

			medienEintragen( ziel, gelesen.getAttribute( 'href' ) || '', gelesen.textContent.trim() );
		} );
	}

	// ⚠️ **Der Baum neben der Suche über «jeden Satz unter Model»** ([D-1011](../docs/NewConcept/90-decision-log.md)) — *sein Wort am
	// 2026-10-28: «eigentlich haben wir doch den tax chooser in dem man suchen kann entweder über baum oder text», und auf der Karte «Erst
	// Text, dann Baum». Ein Dialog je Seite, vom Skript gebaut: links die Knoten (einmal geholt), rechts die Sätze des angeklickten Knotens
	// samt Unterknoten (je Knoten einmal geholt). Ein Klick auf einen Satz wählt ihn wie ein Treffer der Suche und schliesst den Dialog.*
	// *Je Wurzel einmal geholt: «» ist ganz Model, sonst das Ziel eines Feldes (D-1587).*
	var baumKnoten = {};
	var baumWurzel = null;
	var baumSaetze = {};
	var baumFuer   = null;

	function baumDialog() {
		var vorhanden = document.querySelector( '.taxmod-browse' );

		if ( vorhanden ) {
			return vorhanden;
		}

		var worte  = worteTraeger();
		var dialog = document.createElement( 'div' );

		dialog.className = 'taxmod-browse';
		dialog.hidden = true;
		dialog.innerHTML = '<div class="taxmod-browse-shade"></div><div class="taxmod-browse-panel" role="dialog" aria-modal="true">'
			+ '<div class="taxmod-browse-head"><span class="taxmod-browse-title"></span><button type="button" class="taxmod-browse-close" aria-label="×">&times;</button></div>'
			+ '<span class="taxmod-browse-chips" hidden></span>'
			+ '<span class="taxmod-browse-field"><span class="dashicons dashicons-search" aria-hidden="true"></span><input type="search" class="taxmod-browse-filter" autocomplete="off"></span>'
			+ '<div class="taxmod-browse-columns"><div class="taxmod-browse-nodes"></div><div class="taxmod-browse-list"></div></div>'
			+ '<div class="taxmod-browse-foot" hidden><label class="taxmod-browse-amount" hidden><span class="taxmod-browse-amount-word"></span>'
			+ '<input type="number" class="small-text taxmod-browse-amount-value" min="0" step="any"><span class="taxmod-browse-amount-unit"></span></label>'
			+ '<button type="button" class="button button-primary taxmod-browse-ok"></button>'
			+ '<button type="button" class="button taxmod-browse-also" hidden></button>'
			+ '<button type="button" class="button taxmod-browse-cancel"></button></div></div>';
		dialog.querySelector( '.taxmod-browse-title' ).textContent = worte ? ( worte.getAttribute( 'data-browse-title' ) || '' ) : '';
		// D-804/K2 (Nacht-Review 12.12. D7): *«Abbrechen» neben dem Knopf, wie in jedem Dialog.*
		// *Ein Modul mit eigenem `#taxmod-words` (Lager) kennt das Wort nicht — dann vom Träger des Wählers (RecordPick), live 12.12. «×».*
		var abbrechen = worte && worte.hasAttribute( 'data-cancel' ) ? worte : document.querySelector( '.taxmod-pick-words[data-cancel], [data-cancel]' );
		dialog.querySelector( '.taxmod-browse-cancel' ).textContent = ( abbrechen && abbrechen.getAttribute( 'data-cancel' ) ) || '\u00d7';
		dialog.querySelector( '.taxmod-browse-filter' ).placeholder = worte ? ( worte.getAttribute( 'data-browse-filter' ) || '' ) : '';
		dialog.querySelector( '.taxmod-browse-filter' ).addEventListener( 'input', function () {
			knotenFiltern( dialog, this.value );

			// Stefan 12.12.: *die Sätze eines Wählers, der sie schon in der Seite trägt, sucht der Dialog dort, ohne Anfrage.*
			if ( dialog.getAttribute( 'data-mode' ) === 'static' ) {
				dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
				markeSetzen( dialog, null );
				satzWahlBaumFiltern( dialog, this.value );
				satzWahlAnlegen( dialog, baumFuer, this.value );

				return;
			}

			// D-1619 F1: *bei der Knotenwahl gibt es keine Sätze — das Suchfeld filtert nur den Baum.*
			if ( dialog.getAttribute( 'data-mode' ) !== 'node' ) {
				saetzeSuchen( dialog, this );
				fernAnlegen( dialog );
			}
		} );
		document.body.appendChild( dialog );

		return dialog;
	}

	function baumZu() {
		var dialog = document.querySelector( '.taxmod-browse' );

		if ( dialog ) {
			dialog.hidden = true;
		}

		baumAbschicken = null;

		if ( baumFuer ) {
			var knopf = baumFuer.querySelector( '.taxmod-record-browse' );

			if ( knopf && ! knopf.hidden ) {
				knopf.focus();
			}
		}

		baumFuer = null;
	}

	// *Earth #835 (28.12.): a form sent while the tree dialog stands over the page — its own dialog's button, not the tree's choice — changes
	// the page beneath it (live.js places the answer in place, D-1417); the dialog belonged to the page before and would stay over it,
	// catching every click. Inline, the tree belongs to its dialog's form and stays.*
	// Stefan 02.01.2027 («Mehrfachaktion umbuchen nach … Dialog öffnet sich nicht»): *a bar's «Anwenden» opens its dialog in its own
	// submit and stops it (`return false`) — that one-chooser dialog is this tree; a stopped submit sends nothing, the tree stays.*
	document.addEventListener( 'submit', function ( ereignis ) {
		var dialog = document.querySelector( '.taxmod-browse' );

		if ( ereignis.defaultPrevented ) {
			return;
		}

		if ( dialog && ! dialog.hidden && ! dialog.classList.contains( 'is-inline' ) && ! ( ereignis.target instanceof Node && dialog.contains( ereignis.target ) ) ) {
			baumZu();
		}
	} );

	// ⚠️ **Ein Baum, ein Dialog, keine Kaskade** (Stefan 12.12.: «Im Grunde ist es ja immer nur ein Dialog … für den Baum … Wenn wir
	// mehrere Felder haben … dann soll der Baum da inline gezeigt werden, weil Dialog in Dialog irgendwie blöd ist»; D-1467/D-1488,
	// D-1619). *Live 12.12.: «Umbuchen», «Falsches Material» u. a. öffneten den Baumdialog als zweites Fenster über ihrem Dialog.*
	// Steht der Wähler in einem Dialog, steht der eine Baumdialog an Ort und Stelle unter seiner Zeile, sonst über der Seite.
	function baumPlatz( dialog, fuer ) {
		var tafel = fuer && ! baumAbschicken ? fuer.closest( '.taxmod-dialog-panel' ) : null;

		if ( ! tafel ) {
			if ( dialog.parentNode !== document.body ) {
				document.body.appendChild( dialog );
			}

			dialog.classList.remove( 'is-inline' );

			return;
		}

		var zeile = fuer.closest( '.taxmod-form-row' ) || fuer;

		if ( zeile.nextSibling !== dialog ) {
			zeile.parentNode.insertBefore( dialog, zeile.nextSibling );
		}

		dialog.classList.add( 'is-inline' );
	}

	// *Ein Dialog, der nur einen Wähler trägt, ist der eine Baumdialog selbst (Stefan 12.12., D-1619): sein Titel, sein Knopf; die Wahl
	// schickt das Formular des Dialogs ab. Ein Dialog, dessen Inhalt erst beim Öffnen kommt, bleibt, wie er ist — der Baum darin inline.*
	var baumAbschicken = null;

	function einzigerWaehler( tafel ) {
		var koerper = tafel ? tafel.querySelector( ':scope > .taxmod-dialog-body' ) : null;
		var knopf   = tafel ? tafel.querySelector( ':scope > .taxmod-dialog-foot .button-primary' ) : null;

		if ( ! koerper || ! knopf || ! knopf.form ) {
			return null;
		}

		var waehler = Array.prototype.filter.call( koerper.querySelectorAll( '.taxmod-chooser.taxmod-pick, .taxmod-record-pick' ), function ( w ) {
			return ! w.parentElement.closest( '.taxmod-chooser.taxmod-pick, .taxmod-record-pick' );
		} );

		if ( waehler.length !== 1 ) {
			return null;
		}

		var wahl     = waehler[ 0 ];
		var schalter = wahl.querySelector( '.taxmod-chooser.taxmod-pick > .taxmod-dialog-switch' );
		var statisch = wahl.matches( '.taxmod-record-pick' ) && schalter ? satzWahlStatisch( schalter ) : null;
		var baum     = statisch || ( wahl.matches( '.taxmod-record-pick' ) ? wahl.querySelector( '.taxmod-record-browse' )
			: wahl.querySelector( '.taxmod-chooser-tree .taxmod-chooser-row input[type="radio"]' ) );

		// *Nur ein Satz oder ein Knoten — wer einen Bestand oder mehrere wählt, behält seinen Dialog.*
		if ( ! baum || wahl.closest( '.taxmod-shared-pick' ) || wahl.getAttribute( 'data-browse-choose' ) || wahl.querySelector( '.taxmod-record-many' ) ) {
			return null;
		}

		var andere = Array.prototype.some.call( koerper.querySelectorAll( 'input, select, textarea' ), function ( feld ) {
			return ! wahl.contains( feld ) && feld.type !== 'hidden' && ! feld.classList.contains( 'taxmod-dialog-switch' );
		} );

		return andere ? null : { wahl: wahl, statisch: !! statisch, knopf: knopf, titel: tafel.querySelector( ':scope > .taxmod-dialog-head .taxmod-dialog-title' ) };
	}

	function baumAbschliessen( schicken ) {
		if ( ! schicken || ! schicken.knopf.form ) {
			return;
		}

		// *Der Knopf des Dialogs selbst schickt ab — derselbe Weg wie ein Klick darauf, mit seinem Namen und Wert.*
		window.setTimeout( function () {
			schicken.knopf.click();
		}, 0 );
	}

	// *Gerufen vom Zuhörer des einen Baumdialogs auf jeden Dialog-Schalter (unten): true, wenn er den Dialog durch den Baumdialog ersetzt.*
	function einzigerWaehlerOeffnen( schalter ) {
		if ( ! schalter.checked || schalter.closest( '.taxmod-dialog-panel' ) ) {
			return false;
		}

		var tafel   = schalter.parentNode.querySelector( ':scope > .taxmod-dialog > .taxmod-dialog-panel' );
		var einzige = einzigerWaehler( tafel );

		if ( ! einzige ) {
			return false;
		}

		schalter.checked = false;

		var titel = einzige.titel ? einzige.titel.textContent.trim() : '';
		var wort  = einzige.knopf.textContent.trim() || einzige.knopf.value || '';

		baumAbschicken = einzige;

		if ( einzige.statisch ) {
			satzWahlOeffnen( einzige.wahl );
		} else if ( einzige.wahl.matches( '.taxmod-record-pick' ) ) {
			einzige.wahl.querySelector( '.taxmod-record-browse' ).click();
		} else {
			knotenWahlOeffnen( einzige.wahl );
		}

		var dialog = document.querySelector( '.taxmod-browse' );

		if ( ! dialog || dialog.hidden ) {
			baumAbschicken = null;

			return true;
		}

		if ( titel ) {
			dialog.querySelector( '.taxmod-browse-title' ).textContent = titel;
		}

		if ( wort ) {
			dialog.querySelector( '.taxmod-browse-ok' ).textContent = wort;
		}

		return true;
	}

	function holen( adresse, danach ) {
		lesenMitWiederholung( adresse, true ).then( function ( antwort ) {
			danach( antwort && antwort.success ? antwort.data : [] );
		} ).catch( function () {
			danach( null );
		} );
	}

	function knotenZeichnen( dialog, reihen ) {
		var spalte = dialog.querySelector( '.taxmod-browse-nodes' );

		spalte.innerHTML = '';

		reihen.forEach( function ( reihe, i ) {
			var naechste = reihen[ i + 1 ];
			var knopf    = document.createElement( 'button' );

			knopf.type = 'button';
			knopf.className = 'taxmod-browse-node';
			knopf.setAttribute( 'data-node', String( reihe.id ) );
			knopf.setAttribute( 'data-depth', String( reihe.depth ) );

			// Stefan 28.12. (Fertigungsauftrag › Revision): *ein Satz steht als Zeile im Baum — ein Klick wählt ihn, keine zweite Liste.*
			if ( reihe.value !== undefined ) {
				knopf.classList.add( 'taxmod-browse-record' );
				knopf.setAttribute( 'data-taxmod-value', reihe.value );
				knopf.setAttribute( 'data-taxmod-word', reihe.word || reihe.name );
				knopf.setAttribute( 'data-taxmod-search', reihe.search || '' );
				knopf.classList.toggle( 'taxmod-browse-leaf', !! reihe.leaf );
			}

			knopf.style.paddingLeft = ( 0.4 + reihe.depth * 1.1 ) + 'em';
			// Prüftor zu #1018: *der Pfeil zeigt den echten Zustand — er kommt aus `is-open` (CSS), nicht als fester Text.*
			knopf.classList.toggle( 'has-kids', !! ( naechste && naechste.depth > reihe.depth ) );
			knopf.textContent = reihe.name;
			// *Zu Beginn steht die oberste Ebene; tiefer geht es durch Anklicken.*
			knopf.hidden = reihe.depth > 1;
			// *Die oberste Ebene zeigt ihre Kinder, also steht ihr Pfeil offen.*
			knopf.classList.toggle( 'is-open', reihe.depth === 0 && knopf.classList.contains( 'has-kids' ) );
			spalte.appendChild( knopf );
		} );
	}

	// D-1087: *das Suchfeld wie am Wähler (D-1075) — ein Treffer zeigt sich mit allen Knoten über ihm; leer heisst: wieder wie zu Beginn.*
	function knotenFiltern( dialog, text ) {
		var wort   = text.trim().toLowerCase();
		var reihen = Array.prototype.slice.call( dialog.querySelectorAll( '.taxmod-browse-node' ) );
		// *Stefan 19.12.: «6 x 6» zeigte Hardware › Extern und Software › Linux, Unix — das «x» des Maßes stand in ihren Namen.
		// Ein Wort zählt für den Baum erst ab zwei Buchstaben; bleibt keines, bleibt der Baum wie ohne Suche.*
		var woerter = wort.split( /\s+/ ).filter( function ( teil ) {
			return /\p{L}/u.test( teil ) && teil.replace( /[^\p{L}]/gu, '' ).length >= 2;
		} );

		if ( wort === '' || ! woerter.length ) {
			reihen.forEach( function ( reihe ) {
				var tiefe = parseInt( reihe.getAttribute( 'data-depth' ) || '0', 10 );

				reihe.hidden = tiefe > 1;
				reihe.classList.toggle( 'is-open', tiefe === 0 && reihe.classList.contains( 'has-kids' ) );
			} );

			return;
		}

		var zeigen = reihen.map( function () {
			return false;
		} );

		// *Stefan 30.11. «das ist keine Baumansicht mehr»: «16 elektrolyt» stand als Ganzes in keiner Gruppe, der Baum wurde leer. Eine
		// Gruppe zeigt sich, wenn eines der Wörter mit Buchstaben in ihr steht; Zahlen und Werte findet die Suche rechts.*

		reihen.forEach( function ( reihe, i ) {
			var name = reihe.textContent.toLowerCase();

			if ( ! woerter.some( function ( teil ) {
				return name.indexOf( teil ) !== -1;
			} ) ) {
				return;
			}

			zeigen[ i ] = true;
			var tiefe = parseInt( reihe.getAttribute( 'data-depth' ) || '0', 10 );

			for ( var j = i - 1; j >= 0 && tiefe > 0; j-- ) {
				var oben = parseInt( reihen[ j ].getAttribute( 'data-depth' ) || '0', 10 );

				if ( oben < tiefe ) {
					zeigen[ j ] = true;
					reihen[ j ].classList.add( 'is-open' );
					tiefe = oben;
				}
			}
		} );

		reihen.forEach( function ( reihe, i ) {
			reihe.hidden = ! zeigen[ i ];
		} );
	}

	// D-1285, sein Bericht 2026-11-09 «findet kostanten aber nicht jst-xh stecker»: das Suchfeld im Baum findet auch die Sätze
	// selbst, über dieselbe Suche wie das Feld daneben — die Treffer stehen rechts, die passenden Gruppen links.
	var baumWarten = null;

	function saetzeSuchen( dialog, feld ) {
		var quelle = sucheVon( baumFuer );
		var text   = feld.value.trim();
		var chips  = baumFuer ? chipsVon( baumFuer ) : [];

		window.clearTimeout( baumWarten );

		if ( ! quelle || ( text.length < 2 && ! chips.length ) ) {
			dialog.removeAttribute( 'aria-busy' );

			// *Nur eigene Suchtreffer weg — die Sätze einer angeklickten Gruppe bleiben stehen.*
			if ( dialog.getAttribute( 'data-search-hits' ) === '1' ) {
				dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
				dialog.removeAttribute( 'data-search-hits' );
			}

			return;
		}

		// Stefan 01.12. 18:51 «Ich brauche irgendeine Rückmeldung, wenn er lädt … dass er noch sucht. Dann ist es okay, dass er länger
		// braucht.»: *die Anzeige steht sofort, nicht erst nach der Wartezeit — auch wenn ein Chip weggenommen wird.*
		baumSucht( dialog );

		baumWarten = window.setTimeout( function () {
			holen( quelle + unterZiel( baumFuer ) + '&term=' + encodeURIComponent( text ) + chipsAnfrage( baumFuer ), function ( saetze ) {
				if ( feld.value.trim() !== text || ! baumFuer || JSON.stringify( chipsVon( baumFuer ) ) !== JSON.stringify( chips ) ) {
					return;
				}

				saetzeZeichnen( dialog, saetze === null ? null : saetze.filter( function ( satz ) {
					return /^[0-9]+$/.test( String( satz.id ) );
				} ) );
				dialog.setAttribute( 'data-search-hits', '1' );
			} );
		}, 250 );
	}

	// D-1587 an D-806, sein Wort am 2026-11-26 «Alle ja»: *«Mehrere hinzufügen» trägt ab der Schwelle keinen Satz mehr in der Seite. Das
	// Suchfeld fragt den Rand nach Treffern unter dem Ziel; ein angehakter Treffer wandert nach oben und bleibt stehen, auch wenn weiter
	// gesucht wird — abgeschickt werden die Haken mit dem Formular wie bisher.*
	var vieleWarten = null;

	function vielKnopf( kasten, satz ) {
		var zeile = document.createElement( 'label' );
		var haken = document.createElement( 'input' );

		zeile.className = 'taxmod-record-choice' + ( satz.match ? ' taxmod-record-match' : '' );
		haken.type = 'checkbox';
		haken.name = kasten.getAttribute( 'data-name' ) || '';
		haken.value = String( satz.id );

		if ( kasten.getAttribute( 'data-form' ) ) {
			haken.setAttribute( 'form', kasten.getAttribute( 'data-form' ) );
		}

		zeile.appendChild( haken );
		zeile.appendChild( document.createTextNode( ' ' + ( satz.node ? satz.word + ' · ' + satz.node : satz.word ) ) );

		return zeile;
	}

	document.addEventListener( 'input', function ( ereignis ) {
		var feld   = ereignis.target instanceof HTMLInputElement && ereignis.target.classList.contains( 'taxmod-record-many-search' ) ? ereignis.target : null;
		var kasten = feld ? feld.closest( '.taxmod-record-many' ) : null;
		var worte  = worteTraeger( kasten );
		var quelle = worte ? worte.getAttribute( 'data-record-search' ) : '';

		if ( ! kasten ) {
			return;
		}

		var liste = kasten.querySelector( '.taxmod-record-many-hits' );
		var text  = feld.value.trim();

		window.clearTimeout( vieleWarten );

		if ( ! quelle || text.length < 2 ) {
			liste.innerHTML = '';

			return;
		}

		vieleWarten = window.setTimeout( function () {
			holen( quelle + unterZiel( kasten ) + '&term=' + encodeURIComponent( text ), function ( saetze ) {
				if ( feld.value.trim() !== text ) {
					return;
				}

				liste.innerHTML = '';

				( saetze || [] ).forEach( function ( satz ) {
					// *Was schon angehakt oben steht, kommt nicht ein zweites Mal.*
					if ( /^[0-9]+$/.test( String( satz.id ) ) && ! kasten.querySelector( '.taxmod-record-many-kept input[value="' + satz.id + '"]' ) ) {
						liste.appendChild( vielKnopf( kasten, satz ) );
					}
				} );

				if ( ! liste.firstChild ) {
					var leer = document.createElement( 'span' );

					leer.className = 'taxmod-record-nohit';
					leer.textContent = worte.getAttribute( 'data-no-hits' ) || '';
					liste.appendChild( leer );
				}
			} );
		}, 250 );
	} );

	// *Ein Klick, kein `change`: hier wird nichts gewählt im Sinn von D-1551 — der Haken wandert nur an seinen Platz; gesagt wird die
	// Auswahl wie bei jedem Dialog erst mit «OK».*
	document.addEventListener( 'click', function ( ereignis ) {
		var haken  = ereignis.target instanceof HTMLInputElement && ereignis.target.type === 'checkbox' ? ereignis.target : null;
		var kasten = haken ? haken.closest( '.taxmod-record-many' ) : null;

		if ( ! kasten ) {
			return;
		}

		var zeile = haken.closest( '.taxmod-record-choice' );

		if ( haken.checked ) {
			kasten.querySelector( '.taxmod-record-many-kept' ).appendChild( zeile );
		} else if ( zeile.parentNode ) {
			zeile.parentNode.removeChild( zeile );
		}
	} );

	// *Enter im Suchfeld schickt nicht das Formular des Satzes ab — auch nicht das Suchfeld des Baums, der inline in einem Dialog steht.*
	document.addEventListener( 'keydown', function ( ereignis ) {
		if ( ereignis.key === 'Enter' && ereignis.target instanceof HTMLInputElement && ( ereignis.target.classList.contains( 'taxmod-record-many-search' ) || ereignis.target.classList.contains( 'taxmod-browse-filter' ) ) ) {
			ereignis.preventDefault();
		}
	} );

	// *Was der Dialog zeigt, solange er sucht: das Rad von WordPress und das Wort der Seite; ohne Wort bleibt das Rad allein.*
	function baumSucht( dialog ) {
		var liste = dialog.querySelector( '.taxmod-browse-list' );
		var worte = worteTraeger( baumFuer );
		var zeile = document.createElement( 'span' );
		var rad   = document.createElement( 'span' );

		zeile.className = 'taxmod-browse-busy';
		rad.className = 'spinner is-active';
		zeile.appendChild( rad );
		zeile.appendChild( document.createTextNode( ( worte && worte.getAttribute( 'data-searching' ) ) || '' ) );
		liste.innerHTML = '';
		liste.appendChild( zeile );
		dialog.setAttribute( 'aria-busy', 'true' );
	}

	// *Übernommen wird die markierte Wahl: ein Bestand sagt dem Einsatz Material und Ort, dann sein «OK» (D-1619); ein Satz wird gewählt
	// wie ein Treffer der Suche — derselbe Weg, also dasselbe Ergebnis (D-958).*
	function baumUebernehmen( dialog ) {
		var fuer    = baumFuer;
		var bestand = dialog.querySelector( '.taxmod-browse-list [data-place].is-taken' );
		var satz    = dialog.querySelector( '.taxmod-browse-record.is-taken' );

		if ( ! fuer || ( ! bestand && ! satz ) ) {
			return;
		}

		var schicken = baumAbschicken && baumAbschicken.wahl === fuer ? baumAbschicken : null;
		var statisch = dialog.getAttribute( 'data-mode' ) === 'static';
		var mengeFeld = dialog.querySelector( '.taxmod-browse-amount' );
		var menge    = mengeFeld && ! mengeFeld.hidden ? mengeFeld.querySelector( '.taxmod-browse-amount-value' ).value : null;

		baumZu();

		// *Ein Wähler, der seine Sätze in der Seite trägt: derselbe Radioknopf wie im alten Dialog, dann schliesst sein Schalter wie mit «OK»
		// — so gilt alles, was daran hängt (Öffner zeigt die Wahl, Selbstspeichern D-860).*
		if ( statisch && satz ) {
			satzWahlSetzen( fuer, satz.getAttribute( 'data-taxmod-value' ) );
			baumAbschliessen( schicken );

			return;
		}

		if ( bestand ) {
			fuer.dispatchEvent( new CustomEvent( 'taxmod-record-stock', { bubbles: true, detail: {
				thing: parseInt( bestand.getAttribute( 'data-thing' ), 10 ),
				place: parseInt( bestand.getAttribute( 'data-place' ), 10 ),
				word: bestand.getAttribute( 'data-word' ) || '',
				path: bestand.getAttribute( 'data-path' ) || '',
				quantity: menge
			} } ) );

			if ( fuer.getAttribute( 'data-browse-ok' ) ) {
				fuer.dispatchEvent( new CustomEvent( 'taxmod-browse-ok', { bubbles: true } ) );
			}

			return;
		}

		// *Ein Einsatz ohne Trefferliste (nur der Knopf, z. B. der Block «Datensatz» im Editor) erfährt den Satz als Ereignis.*
		fuer.dispatchEvent( new CustomEvent( 'taxmod-record-chosen', { bubbles: true, detail: {
			id: parseInt( satz.getAttribute( 'data-taxmod-value' ), 10 ),
			word: satz.getAttribute( 'data-taxmod-word' ) || ''
		} } ) );

		var liste = fuer.querySelector( '.taxmod-record-hits' );
		var hit   = satz.cloneNode( true );

		hit.classList.remove( 'is-taken' );

		if ( liste ) {
			liste.appendChild( hit );
			trefferNehmen( hit );
			hit.remove();
		}

		baumAbschliessen( schicken );
	}

	function saetzeZeichnen( dialog, saetze ) {
		dialog.removeAttribute( 'aria-busy' );
		dialog.removeAttribute( 'data-search-hits' );
		baumGewaehlt( dialog, null );
		var liste = dialog.querySelector( '.taxmod-browse-list' );
		var worte = worteTraeger( baumFuer );

		liste.innerHTML = '';

		if ( saetze === null || saetze.length === 0 ) {
			var leer = document.createElement( 'span' );

			leer.className = 'taxmod-record-nohit';
			// *Stefan 01.12. 08:32: a request the server refused read «Nichts gefunden» — a failure now says it failed.*
			leer.textContent = worte ? ( ( saetze === null && worte.getAttribute( 'data-failed' ) ) || worte.getAttribute( 'data-no-hits' ) || '' ) : '';
			liste.appendChild( leer );
			fernAnlegen( dialog );

			return;
		}

		saetze.forEach( function ( satz ) {
			var knopf = document.createElement( 'button' );

			knopf.type = 'button';
			knopf.className = 'taxmod-record-hit taxmod-browse-record' + ( satz.match ? ' taxmod-record-match' : '' );
			knopf.textContent = satz.node ? satz.word + ' · ' + satz.node : satz.word;
			knopf.setAttribute( 'data-taxmod-value', String( satz.id ) );
			knopf.setAttribute( 'data-taxmod-word', satz.word );

			if ( satz.quantity !== undefined && satz.quantity !== null ) {
				var menge = document.createElement( 'span' );

				menge.className = 'taxmod-browse-quantity';
				menge.textContent = satz.quantity + ( satz.unit ? ' ' + satz.unit : '' );
				knopf.appendChild( menge );
			}

			// Stefan 30.12. «ist die falsche sicherung»: *ein Hinweis des Einsatzes zum Treffer (z. B. andere Bauform) steht in der Zeile; er
			// sperrt nichts.*
			if ( satz.note ) {
				var hinweis = document.createElement( 'span' );

				hinweis.className = 'taxmod-browse-note';
				hinweis.textContent = satz.note;
				knopf.appendChild( hinweis );
			}

			liste.appendChild( knopf );

			// Stefan 02.12. 19:30 «Ich will das oben anwählen und dann möchte ich auf Übernehmen klicken. Und nicht noch ein blaues Kästchen
			// drunter.»: *liegt das Material an genau einem Ort, ist die Zeile selbst der Bestand (Material + Ort, D-1602) — der Ort steht
			// als Text in ihr. Nur bei mehreren Orten wählt man darunter den Ort.*
			if ( Array.isArray( satz.places ) && satz.places.length === 1 ) {
				var einziger = satz.places[ 0 ];
				var wo       = document.createElement( 'span' );

				knopf.setAttribute( 'data-thing', String( satz.id ) );
				knopf.setAttribute( 'data-place', String( einziger.place ) );
				knopf.setAttribute( 'data-word', satz.word );
				knopf.setAttribute( 'data-path', einziger.path || '' );
				wo.className = 'taxmod-browse-where';
				wo.textContent = einziger.path || '#' + einziger.place;
				knopf.appendChild( wo );

				return;
			}

			// D-1619: *ein Treffer mit Beständen zeigt sie darunter — ein Bestand ist Material + Ort (D-1602), gewählt wird er.*
			if ( Array.isArray( satz.places ) ) {
				var orte = document.createElement( 'span' );

				orte.className = 'taxmod-browse-stocks';
				satz.places.forEach( function ( ort ) {
					var b = document.createElement( 'button' );

					b.type = 'button';
					b.className = 'taxmod-browse-stock';
					b.setAttribute( 'data-thing', String( satz.id ) );
					b.setAttribute( 'data-place', String( ort.place ) );
					b.setAttribute( 'data-word', satz.word );
					b.setAttribute( 'data-path', ort.path || '' );
					b.textContent = ( ort.path || '#' + ort.place ) + ' · ' + ort.quantity + ( ort.unit ? ' ' + ort.unit : '' );
					orte.appendChild( b );
				} );

				if ( ! satz.places.length && worte && worte.getAttribute( 'data-no-place' ) ) {
					orte.textContent = worte.getAttribute( 'data-no-place' );
				}

				liste.appendChild( orte );
			}
		} );

		fernAnlegen( dialog );
	}

	// D-1619: *die Chips des Einsatzes stehen über dem Suchfeld des Baums, jeder mit × weg; dann sucht der Baum neu.*
	function baumChips( dialog ) {
		var leiste = dialog.querySelector( '.taxmod-browse-chips' );
		var chips  = baumFuer ? chipsVon( baumFuer ) : [];

		leiste.innerHTML = '';
		leiste.hidden = ! chips.length;

		chips.forEach( function ( chip, stelle ) {
			leiste.appendChild( chipBauen( baumFuer, chips, stelle, function () {
				baumChips( dialog );
				saetzeSuchen( dialog, dialog.querySelector( '.taxmod-browse-filter' ) );
			} ) );
		} );

		// D-1642: *Rücksetzen — jeder Chip zurück auf die Regel der Kategorie; übernommen heisst das: keine Vorgaben.*
		if ( chips.some( function ( chip ) { return typeof chip === 'object' && chip !== null && chip.rule !== chip.base; } ) ) {
			var zurueck = document.createElement( 'button' );
			var worte   = worteTraeger();

			zurueck.type = 'button';
			zurueck.className = 'button taxmod-demand-reset';
			zurueck.innerHTML = '<span class="dashicons dashicons-undo" aria-hidden="true"></span>';
			zurueck.title = ( worte && worte.getAttribute( 'data-demand-reset' ) ) || '';
			zurueck.setAttribute( 'aria-label', zurueck.title );
			zurueck.addEventListener( 'click', function () {
				baumFuer.setAttribute( 'data-chips', JSON.stringify( chips.map( function ( chip ) {
					return typeof chip === 'object' && chip !== null ? Object.assign( {}, chip, { rule: chip.base } ) : chip;
				} ) ) );
				baumChips( dialog );
				saetzeSuchen( dialog, dialog.querySelector( '.taxmod-browse-filter' ) );
			} );
			leiste.appendChild( zurueck );
		}
	}

	// Stefan 01.12. 18:53 «Ich brauche einen Button, ich selektiere das und dann wird Übernehmen freigeschaltet, wenn was selektiert
	// ist.»: *ein Klick markiert nur; übernommen wird mit dem Knopf unten — dem Wort des Einsatzes (z. B. «Ins Gebinde umbuchen»),
	// sonst dem der Seite. Keine Zeile mit der Wahl daneben: die Wahl steht markiert in der Liste.*
	function baumFuss( dialog ) {
		var fuss  = dialog.querySelector( '.taxmod-browse-foot' );
		var worte = worteTraeger( baumFuer );
		var ok    = ( baumFuer && baumFuer.getAttribute( 'data-browse-ok' ) ) || ( worte && ( worte.getAttribute( 'data-take' ) || worte.getAttribute( 'data-ok' ) ) ) || '\u2713';

		fuss.hidden = false;
		fuss.querySelector( '.taxmod-browse-ok' ).textContent = ok;
		// Stefan 30.12. «duplizieren und anpassen»: *ein Einsatz kann einen zweiten Knopf neben «Übernehmen» nennen (data-browse-also);
		// er nimmt dieselbe Wahl und meldet sie als «taxmod-browse-also» — was damit geschieht, entscheidet das Modul.*
		var auch = fuss.querySelector( '.taxmod-browse-also' );
		var auchWort = baumFuer ? ( baumFuer.getAttribute( 'data-browse-also' ) || '' ) : '';
		auch.textContent = auchWort;
		auch.hidden = auchWort === '';
		baumMenge( dialog );
		baumGewaehlt( dialog, null );
	}

	// Stefan 30.12. «Wie viel Stück würde er hier denn ins Gebinde buchen? … Da sollten wir eine Zahl angeben»: *ein Einsatz, der
	// eine Menge bucht, nennt sie vorbelegt (data-browse-quantity); sie steht im Fuß neben seinem Knopf und reist mit dem Bestand.*
	function baumMenge( dialog ) {
		var feld  = dialog.querySelector( '.taxmod-browse-amount' );
		var menge = baumFuer ? baumFuer.getAttribute( 'data-browse-quantity' ) : null;

		feld.hidden = menge === null;

		if ( menge === null ) {
			return;
		}

		feld.querySelector( '.taxmod-browse-amount-word' ).textContent = baumFuer.getAttribute( 'data-browse-quantity-word' ) || '';
		feld.querySelector( '.taxmod-browse-amount-unit' ).textContent = baumFuer.getAttribute( 'data-browse-unit' ) || '';
		feld.querySelector( '.taxmod-browse-amount-value' ).value = menge;
	}

	// *Die Wahl im Dialog: höchstens ein Satz oder ein Bestand ist markiert; der Knopf ist nur mit einer Wahl frei.*
	function baumGewaehlt( dialog, element ) {
		dialog.querySelectorAll( '.taxmod-browse-record.is-taken, .taxmod-browse-stock.is-taken' ).forEach( function ( alt ) {
			alt.classList.remove( 'is-taken' );
		} );

		if ( element ) {
			element.classList.add( 'is-taken' );
		}

		dialog.querySelector( '.taxmod-browse-ok' ).disabled = ! element;
		dialog.querySelector( '.taxmod-browse-also' ).disabled = ! element || ! element.classList.contains( 'taxmod-browse-record' );
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-browse' ) : null;
		var worte = worteTraeger( knopf ? knopf.closest( '.taxmod-record-pick' ) : null );

		if ( ! knopf || ! worte || ! worte.getAttribute( 'data-record-nodes' ) ) {
			return;
		}

		ereignis.preventDefault();
		var vorher = baumFuer;
		baumFuer = knopf.closest( '.taxmod-record-pick' );

		var dialog = baumDialog();

		baumPlatz( dialog, baumFuer );
		dialog.removeAttribute( 'data-mode' );
		dialog.querySelector( '.taxmod-browse-filter' ).placeholder = worte.getAttribute( 'data-browse-filter' ) || '';
		dialog.hidden = false;
		dialog.querySelector( '.taxmod-browse-title' ).textContent = ( baumFuer && baumFuer.getAttribute( 'data-browse-title' ) ) || worte.getAttribute( 'data-browse-title' ) || '';
		baumChips( dialog );
		baumFuss( dialog );

		// D-1642: *die Chips mit Regel kommen beim ersten Öffnen nach; dann sucht der Baum mit ihnen.*
		if ( baumFuer && baumFuer.getAttribute( 'data-browse-demands' ) && ! baumFuer.hasAttribute( 'data-demand-fields' ) ) {
			var fuerVorgaben = baumFuer;

			vorgabenLaden( fuerVorgaben, function () {
				if ( baumFuer === fuerVorgaben && ! dialog.hidden ) {
					baumChips( dialog );
					saetzeSuchen( dialog, dialog.querySelector( '.taxmod-browse-filter' ) );
				}
			} );
		}
		dialog.querySelector( '.taxmod-browse-filter' ).focus();

		var wurzel  = unterZiel( baumFuer );
		// D-1387: *ein Einsatz darf mit einem Suchwort öffnen, das kein Chip ist — ein einfacher Name bleibt Suchtext.*
		var begriff = ( baumFuer && baumFuer.getAttribute( 'data-browse-term' ) ) || '';

		// *Mit Chips sucht der Baum sofort — der Einsatz bringt seine Kriterien mit (D-1590 (3)).*
		if ( chipsVon( baumFuer ).length || ( vorher !== baumFuer && baumFuer.hasAttribute( 'data-record-search' ) ) ) {
			dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
			dialog.querySelector( '.taxmod-browse-filter' ).value = begriff;
			saetzeSuchen( dialog, dialog.querySelector( '.taxmod-browse-filter' ) );
		}

		if ( baumWurzel === wurzel ) {
			return;
		}

		// *Ein anderes Feld sucht woanders: Knoten, Sätze und Filter des vorigen gehören nicht hierher.*
		baumWurzel = wurzel;

		if ( ! chipsVon( baumFuer ).length && ! begriff ) {
			dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
			dialog.querySelector( '.taxmod-browse-filter' ).value = '';
			dialog.removeAttribute( 'data-search-hits' );
		}

		if ( Object.prototype.hasOwnProperty.call( baumKnoten, wurzel ) ) {
			knotenZeichnen( dialog, baumKnoten[ wurzel ] );

			return;
		}

		baumKnoten[ wurzel ] = [];
		knotenZeichnen( dialog, [] );
		holen( worte.getAttribute( 'data-record-nodes' ) + wurzel, function ( reihen ) {
			baumKnoten[ wurzel ] = reihen || [];

			if ( reihen === null ) {
				// *A refused request is not remembered as an empty tree; the next opening asks again.*
				delete baumKnoten[ wurzel ];
			}

			if ( baumWurzel === wurzel ) {
				knotenZeichnen( dialog, reihen || [] );

				if ( reihen === null && worte.getAttribute( 'data-failed' ) ) {
					dialog.querySelector( '.taxmod-browse-nodes' ).textContent = worte.getAttribute( 'data-failed' );
				}
			}
		} );
	} );

	// Stefan 20.12. (tablet, «… der Plus-Button, der dann gleich … die Maske zum Material erstellen bietet»): a chooser whose module
	// names its own «Neu»-mask (`data-browse-mask`, the switch of its dialog) creates there — group, name and the module's fields —
	// instead of in the tree; the typed word goes into the mask's name field (`data-browse-mask-name`).
	function maskeOeffnen( wahl, wort ) {
		var schalter = wahl ? document.getElementById( wahl.getAttribute( 'data-browse-mask' ) || '' ) : null;
		var name     = wahl ? wahl.getAttribute( 'data-browse-mask-name' ) || '' : '';
		var feld     = name !== '' ? document.querySelector( '[name="' + CSS.escape( name ) + '"]' ) : null;

		if ( ! schalter ) {
			return false;
		}

		if ( feld && wort !== '' ) {
			feld.value = wort;
			feld.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}

		schalter.checked = true;
		schalter.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		if ( feld ) {
			feld.focus();
		}

		return true;
	}

	// *Mit Maske öffnet das «+» sie gleich, ohne den Baum (vor dessen Zuhörer, darum in der Fangphase).*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-browse-create' ) : null;
		var wahl  = knopf ? knopf.closest( '.taxmod-record-pick[data-browse-mask]' ) : null;

		if ( ! wahl ) {
			return;
		}

		var schnell = wahl.querySelector( '.taxmod-record-quick' );

		if ( maskeOeffnen( wahl, schnell ? schnell.value.trim() : '' ) ) {
			ereignis.preventDefault();
			ereignis.stopImmediatePropagation();
		}
	}, true );

	// Earth r113 (Stefan 01.01.2027 «47 nF … nicht übernommen»): *«OK» eines Dialogs schliesst nicht über ungültigen Feldern —
	// sonst blockt der Browser danach das Absenden stumm («invalid form control … not focusable»). Das erste ungültige Feld wird
	// gezeigt und gemeldet; der Dialog bleibt offen.*
	function ungueltigIn( bereich ) {
		var felder = bereich ? bereich.querySelectorAll( 'input, select, textarea' ) : [];

		for ( var i = 0; i < felder.length; i++ ) {
			if ( felder[ i ].willValidate && ! felder[ i ].checkValidity() ) {
				return felder[ i ];
			}
		}

		return null;
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var ok    = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-dialog-ok' ) : null;
		var feld  = ok ? ungueltigIn( ok.closest( '.taxmod-dialog-panel' ) ) : null;

		if ( ! feld ) {
			return;
		}

		ereignis.preventDefault();
		ereignis.stopImmediatePropagation();
		fehlerZeigen( feld );
		feld.reportValidity();
	}, true );

	// *Die Meldung steht auch im Dialog selbst, nicht nur in der Blase des Browsers, die nach einem Augenblick verschwindet.*
	function fehlerZeigen( feld ) {
		var ort     = feld.closest( 'label' ) || feld.parentNode;
		var meldung = ort.querySelector( ':scope > .taxmod-error[data-fuer-feld]' );

		if ( ! meldung ) {
			meldung = document.createElement( 'span' );
			meldung.className = 'taxmod-error';
			meldung.setAttribute( 'role', 'alert' );
			meldung.setAttribute( 'data-fuer-feld', '' );
			ort.appendChild( meldung );
		}

		meldung.textContent = ( feld.title ? feld.title + ': ' : '' ) + '«' + feld.value + '» ' + ( feld.validationMessage || '' );
	}

	document.addEventListener( 'input', function ( ereignis ) {
		var feld = ereignis.target;
		var ort  = feld instanceof Element ? ( feld.closest( 'label' ) || feld.parentNode ) : null;
		var meldung = ort ? ort.querySelector( ':scope > .taxmod-error[data-fuer-feld]' ) : null;

		if ( meldung && feld.checkValidity && feld.checkValidity() ) {
			meldung.remove();
		}
	} );

	// *Und wird ein Formular mit einem ungültigen Feld in einem geschlossenen Dialog abgeschickt, öffnet der Dialog und meldet es.*
	document.addEventListener( 'invalid', function ( ereignis ) {
		var feld    = ereignis.target;
		var dialog  = feld instanceof Element ? feld.closest( '.taxmod-chooser' ) : null;
		var schalter = dialog ? dialog.querySelector( ':scope > .taxmod-dialog-switch' ) : null;

		if ( ! schalter || schalter.checked ) {
			return;
		}

		schalter.checked = true;
		schalter.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		window.setTimeout( function () {
			fehlerZeigen( feld );
			feld.reportValidity();
		}, 0 );
	}, true );

	// *Nach «Übernehmen» in der Maske zeigt das leere Feld, was beim Buchen neu angelegt wird.*
	document.addEventListener( 'click', function ( ereignis ) {
		var ok = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-dialog-ok' ) : null;

		if ( ! ok ) {
			return;
		}

		document.querySelectorAll( '.taxmod-record-pick[data-browse-mask="' + CSS.escape( ok.getAttribute( 'for' ) || '' ) + '"]' ).forEach( function ( wahl ) {
			var feld    = document.querySelector( '[name="' + CSS.escape( wahl.getAttribute( 'data-browse-mask-name' ) || '' ) + '"]' );
			var schnell = wahl.querySelector( '.taxmod-record-quick' );

			if ( feld && schnell ) {
				schnell.placeholder = feld.value.trim() !== '' ? '+ ' + feld.value.trim() : schnell.getAttribute( 'data-placeholder' ) || schnell.placeholder;

				// Earth r113: *ein vorher getippter Suchtext und seine Trefferliste verdeckten den Platzhalter — sie weichen dem Namen.*
				if ( feld.value.trim() !== '' ) {
					var treffer = wahl.querySelector( '.taxmod-record-hits' );

					schnell.value = '';

					if ( treffer ) {
						treffer.hidden = true;
					}
				}
			}
		} );
	} );

	// F26b: *das «+» neben dem Baum öffnet denselben Dialog (der Zuhörer oben, es ist auch ein Baumknopf) mit dem getippten Namen.*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf  = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-browse-create' ) : null;
		var dialog = knopf ? document.querySelector( '.taxmod-browse' ) : null;

		if ( ! dialog || dialog.hidden || baumFuer !== knopf.closest( '.taxmod-record-pick' ) ) {
			return;
		}

		var feld   = baumFuer.querySelector( '.taxmod-record-quick' );
		var filter = dialog.querySelector( '.taxmod-browse-filter' );

		if ( feld && feld.value.trim() !== '' ) {
			filter.value = feld.value.trim();
			filter.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}

		fernAnlegen( dialog );
		filter.focus();
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var ziel   = ereignis.target instanceof Element ? ereignis.target : null;
		var dialog = ziel ? ziel.closest( '.taxmod-browse' ) : null;

		if ( ! dialog ) {
			return;
		}

		if ( ziel.closest( '.taxmod-browse-close' ) || ziel.closest( '.taxmod-browse-cancel' ) || ziel.classList.contains( 'taxmod-browse-shade' ) ) {
			baumZu();

			return;
		}

		var bestand = ziel.closest( '.taxmod-browse-list [data-place]' );

		if ( bestand && baumFuer ) {
			baumGewaehlt( dialog, bestand );

			return;
		}

		if ( dialog.getAttribute( 'data-mode' ) === 'node' ) {
			knotenWahlKlick( dialog, ziel );

			return;
		}

		if ( ziel.closest( '.taxmod-browse-ok' ) && baumFuer ) {
			baumUebernehmen( dialog );

			return;
		}

		if ( ziel.closest( '.taxmod-browse-also' ) && baumFuer ) {
			var markiert = dialog.querySelector( '.taxmod-browse-record.is-taken' );
			var einsatz  = baumFuer;

			if ( markiert ) {
				baumZu();
				einsatz.dispatchEvent( new CustomEvent( 'taxmod-browse-also', { bubbles: true, detail: {
					id: parseInt( markiert.getAttribute( 'data-taxmod-value' ), 10 ),
					word: markiert.getAttribute( 'data-taxmod-word' ) || ''
				} } ) );
			}

			return;
		}

		var satz = ziel.closest( '.taxmod-browse-record' );

		// *Wo nur ein Bestand gewählt werden kann, wählt der Klick auf das Material nichts — die Orte darunter wählen.*
		if ( satz && baumFuer && baumFuer.getAttribute( 'data-browse-choose' ) === 'stock' ) {
			return;
		}

		if ( satz && baumFuer ) {
			baumGewaehlt( dialog, satz );

			// Stefan 28.12.: *im Baum eines Wählers mit Sätzen in der Seite wählt der Klick den Satz und schliesst.*
			if ( dialog.getAttribute( 'data-mode' ) === 'static' ) {
				baumUebernehmen( dialog );
			}

			return;
		}

		var knoten = ziel.closest( '.taxmod-browse-node' );

		if ( ! knoten ) {
			return;
		}

		var tiefe = parseInt( knoten.getAttribute( 'data-depth' ) || '0', 10 );
		var auf   = ! knoten.classList.contains( 'is-open' );
		var lauf  = knoten.nextElementSibling;

		// *Im Satzbaum ist ein Ast keine Wahl — er klappt nur und sieht danach nicht gewählt aus (Prüftor zu #1018).*
		if ( dialog.getAttribute( 'data-mode' ) !== 'static' ) {
			dialog.querySelectorAll( '.taxmod-browse-node.is-active' ).forEach( function ( alt ) {
				alt.classList.remove( 'is-active' );
			} );
			knoten.classList.add( 'is-active' );
		}
		knoten.classList.toggle( 'is-open', auf );

		// *Auf: die Kinder zeigen; zu: alles darunter verbergen.*
		while ( lauf && parseInt( lauf.getAttribute( 'data-depth' ) || '0', 10 ) > tiefe ) {
			var eigene = parseInt( lauf.getAttribute( 'data-depth' ) || '0', 10 );

			if ( auf ) {
				lauf.hidden = eigene !== tiefe + 1;
			} else {
				lauf.hidden = true;
				lauf.classList.remove( 'is-open' );
			}

			lauf = lauf.nextElementSibling;
		}

		// *Die Sätze stehen im Baum (Stefan 28.12.): ein Ast klappt nur auf und zu.*
		if ( dialog.getAttribute( 'data-mode' ) === 'static' ) {
			return;
		}

		var id    = knoten.getAttribute( 'data-node' );
		var worte = worteTraeger( baumFuer );

		// D-1087: *ein Modul erfährt, welchen Ast er geöffnet hat — das Lager schlägt ihn für «Neues Material» vor.*
		if ( baumFuer ) {
			baumFuer.dispatchEvent( new CustomEvent( 'taxmod-browse-node', { bubbles: true, detail: { node: parseInt( id, 10 ) } } ) );
		}

		// *Je Feld gemerkt, nicht je Knoten allein: die Vorbelegung eines Feldes ordnet und filtert die Sätze desselben Knotens anders.*
		var fuerFeld = unterZiel( baumFuer );
		// D-1619: *ein Einsatz kann den Ast mit eigener Adresse lesen (z. B. Bestand mit Orten); gemerkt je Adresse.*
		var ast      = ( baumFuer && baumFuer.getAttribute( 'data-record-branch' ) ) || worte.getAttribute( 'data-record-branch' );
		var stelle   = id + fuerFeld + ( baumFuer && baumFuer.getAttribute( 'data-record-branch' ) ? '|' + ast : '' );

		if ( Object.prototype.hasOwnProperty.call( baumSaetze, stelle ) ) {
			saetzeZeichnen( dialog, baumSaetze[ stelle ] );

			return;
		}

		baumSucht( dialog );

		holen( ast + fuerFeld + '&node=' + encodeURIComponent( id ), function ( saetze ) {
			if ( saetze !== null ) {
				baumSaetze[ stelle ] = saetze;
			}

			if ( knoten.classList.contains( 'is-active' ) ) {
				saetzeZeichnen( dialog, saetze );
			}
		} );
	} );

	// ⚠️ **Auch der alte Satzdialog wird der eine Baumdialog** (Stefan 12.12.: «Im Grunde ist es ja immer nur ein Dialog … für den Baum.
	// Und der steigt natürlich an unterschiedlichen Ästen ein … Aber es sollte eigentlich immer der gleiche Dialog sein»). *Live 12.12.:
	// «Wählen: Lieferant» zeigte eine flache Radioliste, «Shop zum Vergleich» einen Radiobaum — beides der Satzdialog aus D-1182, der seine
	// Sätze schon in der Seite trägt (RecordPick::field). Wie bei der Knotenwahl unten wird nichts geholt: Äste und Sätze kommen aus dem
	// Wähler, gewählt wird über seinen Radioknopf. Mehrfachwahl (Haken) bleibt beim alten Dialog.*
	function satzWahlStatisch( schalter ) {
		var wahl  = schalter.parentNode;
		var wurzel = wahl && wahl.parentNode;

		if ( ! wahl.matches || ! wahl.matches( '.taxmod-chooser.taxmod-pick' ) || ! wurzel || ! wurzel.matches || ! wurzel.matches( '.taxmod-record-pick:not(.taxmod-record-remote)' ) ) {
			return null;
		}

		if ( wurzel.closest( '.taxmod-shared-pick' ) || wahl.querySelector( '.taxmod-record-many, .taxmod-record-choice input[type="checkbox"]' ) || ! wahl.querySelector( '.taxmod-record-columns .taxmod-record-choice input[type="radio"]' ) ) {
			return null;
		}

		return wurzel;
	}

	function satzWahlReihen( wurzel ) {
		return Array.prototype.map.call( wurzel.querySelectorAll( '.taxmod-record-list > .taxmod-record-group' ), function ( gruppe ) {
			var nummer = gruppe.getAttribute( 'data-taxmod-group' );
			var knoten = wurzel.querySelector( '.taxmod-record-node[data-taxmod-group="' + nummer + '"]' );
			var name   = knoten ? knoten.cloneNode( true ) : null;

			if ( name ) {
				name.querySelectorAll( '.taxmod-record-count' ).forEach( function ( zahl ) {
					zahl.remove();
				} );
			}

			return {
				id: nummer,
				name: name ? name.textContent.trim() : '',
				depth: parseInt( gruppe.getAttribute( 'data-taxmod-depth' ) || '0', 10 ),
				an: !! gruppe.querySelector( 'input[type="radio"]:checked' )
			};
		} );
	}

	// Stefan 28.12.: *die Sätze stehen im Baum, also filtert die Suche den Baum selbst — ein Satz bleibt, wenn jedes Wort in seinem
	// Suchtext steht; ein Ast bleibt, wenn sein Name ein Wort mit mindestens zwei Buchstaben enthält (Stefan 19.12. «6 x 6») oder ein
	// Satz unter ihm bleibt, und steht dann offen. Leer: der Baum wie zu Beginn, der Weg zur Wahl offen.*
	function satzWahlBaumFiltern( dialog, text ) {
		var woerter = ( text || '' ).trim().toLowerCase().split( /\s+/ ).filter( Boolean );
		var reihen  = Array.prototype.slice.call( dialog.querySelectorAll( '.taxmod-browse-node' ) );
		var tiefe   = function ( reihe ) {
			return parseInt( reihe.getAttribute( 'data-depth' ) || '0', 10 );
		};

		if ( ! woerter.length ) {
			reihen.forEach( function ( reihe ) {
				reihe.hidden = tiefe( reihe ) > 1;
				reihe.classList.toggle( 'is-open', tiefe( reihe ) === 0 && reihe.classList.contains( 'has-kids' ) );
			} );
			reihen.filter( function ( reihe ) {
				return reihe.classList.contains( 'is-taken' );
			} ).forEach( wegAufklappen );

			return;
		}

		var namen  = woerter.filter( function ( wort ) {
			return /\p{L}/u.test( wort ) && wort.replace( /[^\p{L}]/gu, '' ).length >= 2;
		} );
		var zeigen = reihen.map( function ( reihe ) {
			if ( reihe.hasAttribute( 'data-taxmod-value' ) ) {
				var suche = ( reihe.getAttribute( 'data-taxmod-search' ) || reihe.textContent ).toLowerCase();

				if ( woerter.every( function ( wort ) {
					return suche.indexOf( wort ) !== -1;
				} ) ) {
					return true;
				}
			}

			var name = reihe.textContent.toLowerCase();

			return ! reihe.classList.contains( 'taxmod-browse-leaf' ) && namen.some( function ( wort ) {
				return name.indexOf( wort ) !== -1;
			} );
		} );

		reihen.forEach( function ( reihe ) {
			reihe.classList.remove( 'is-open' );
		} );

		reihen.forEach( function ( reihe, i ) {
			if ( ! zeigen[ i ] ) {
				return;
			}

			for ( var j = i - 1, oben = tiefe( reihe ); j >= 0 && oben > 0; j-- ) {
				if ( tiefe( reihen[ j ] ) < oben ) {
					zeigen[ j ] = true;
					reihen[ j ].classList.add( 'is-open' );
					oben = tiefe( reihen[ j ] );
				}
			}
		} );

		reihen.forEach( function ( reihe, i ) {
			reihe.hidden = ! zeigen[ i ];
		} );
	}

	// Stefan 28.12. («oben drücken und dann unten nochmal. Das ist Quatsch»): *die Zeilen des einen Baums für einen Wähler, der seine
	// Sätze in der Seite trägt — jeder Ast, darunter seine Sätze als Zeilen. Hat ein Ast genau einen Satz und keine Unteräste, ist der
	// Ast selbst die Zeile des Satzes: ein Klick auf ihn wählt ihn.*
	function satzWahlBaumReihen( wurzel ) {
		var aeste  = satzWahlReihen( wurzel );
		var reihen = [];
		var satz   = function ( wahl ) {
			var radio = wahl.querySelector( 'input[type="radio"]' );

			return radio && radio.value !== '' ? { value: radio.value, word: wahl.textContent.trim(), search: wahl.getAttribute( 'data-taxmod-search' ) || '', an: radio.checked } : null;
		};

		// *Eine Wahl, die in keinem Ast steht («#123»), steht oben; «—» nicht — weg geht eine Wahl über den Mülleimer.*
		wurzel.querySelectorAll( '.taxmod-record-list > .taxmod-record-choice' ).forEach( function ( wahl ) {
			var s = satz( wahl );

			if ( s ) {
				reihen.push( { id: '', name: s.word, depth: 0, an: s.an, value: s.value, word: s.word, search: s.search, leaf: true } );
			}
		} );

		aeste.forEach( function ( ast, i ) {
			var gruppe = wurzel.querySelector( '.taxmod-record-list > .taxmod-record-group[data-taxmod-group="' + ast.id + '"]' );
			var saetze = gruppe ? Array.prototype.map.call( gruppe.querySelectorAll( '.taxmod-record-choice' ), satz ).filter( Boolean ) : [];
			var unter  = aeste[ i + 1 ] && aeste[ i + 1 ].depth > ast.depth;

			if ( saetze.length === 1 && ! unter ) {
				// *Die Zeile zeigt den Satz selbst («ESP32 BT2PS2 (SMD) · Rev 1»), damit man sieht, was der Klick wählt.*
				reihen.push( { id: ast.id, name: saetze[ 0 ].word, depth: ast.depth, an: saetze[ 0 ].an, value: saetze[ 0 ].value, word: saetze[ 0 ].word,
					search: saetze[ 0 ].search + ' ' + ast.name.toLowerCase() } );

				return;
			}

			reihen.push( { id: ast.id, name: ast.name, depth: ast.depth, an: false } );
			// *Unter seinem Ast steht ein Satz ohne den Namen des Astes davor («Rev 2» unter «ESP32 BT2PS2 (THT)»).*
			var vorn = ast.name + ' · ';

			saetze.forEach( function ( s ) {
				var kurz = s.word.indexOf( vorn ) === 0 && s.word.length > vorn.length ? s.word.slice( vorn.length ) : s.word;

				reihen.push( { id: '', name: kurz, depth: ast.depth + 1, an: s.an, value: s.value, word: s.word, search: s.search, leaf: true } );
			} );
		} );

		return reihen;
	}

	function satzWahlSetzen( wurzel, wert ) {
		var radio = Array.prototype.find.call( wurzel.querySelectorAll( '.taxmod-record-choice input[type="radio"]' ), function ( r ) {
			return r.value === wert;
		} );
		var schalter = wurzel.querySelector( '.taxmod-chooser.taxmod-pick > .taxmod-dialog-switch' );

		if ( radio && ! radio.checked ) {
			radio.checked = true;
			radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		if ( schalter ) {
			schalter.checked = false;
			schalter.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	// *«+ «Wort» anlegen» bleibt (D-1488): hat kein Satz genau das getippte Wort und erlaubt der Wähler Anlegen, steht der Knopf unter den
	// Treffern; angelegt wird wie im alten Dialog, danach ist der neue Satz gewählt.*
	function satzWahlAnlegen( dialog, wurzel, text ) {
		var platz = wurzel.querySelector( '.taxmod-record-new' );
		var tat   = platz ? platz.querySelector( '.taxmod-record-new-go' ) : null;
		var wort  = ( text || '' ).trim();
		var klein = wort.toLowerCase();

		if ( ! tat || wort === '' || Array.prototype.some.call( wurzel.querySelectorAll( '.taxmod-record-choice' ), function ( wahl ) {
			return wahl.textContent.trim().toLowerCase() === klein;
		} ) ) {
			return;
		}

		var knopf  = document.createElement( 'button' );
		var muster = tat.textContent;

		knopf.type = 'button';
		knopf.className = 'button taxmod-record-create taxmod-browse-create';
		knopf.textContent = '+ ' + ( muster.indexOf( '%s' ) >= 0 ? muster.replace( '%s', wort ) : muster + ' «' + wort + '»' );
		knopf.addEventListener( 'click', function () {
			var schicken = baumAbschicken && baumAbschicken.wahl === wurzel ? baumAbschicken : null;

			knopf.disabled = true;
			neuAnlegen( platz, wort ).then( function ( wert ) {
				if ( wert === null ) {
					knopf.disabled = false;

					return;
				}

				baumZu();
				satzWahlSetzen( wurzel, wert );
				baumAbschliessen( schicken );
			} );
		} );
		dialog.querySelector( '.taxmod-browse-list' ).appendChild( knopf );
	}

	// F26b (Stefan 18.12. «wir müssen Materialien anlegen können, was wir aktuell nicht können»): *ein Wähler, der sucht (ab 500 Sätzen,
	// D-1587), legt im einen Baumdialog an wie der in der Seite (D-1488): getippt wird oben, die Gruppe ist der links gewählte Knoten; hat
	// kein Treffer genau das Wort, steht «+ «Wort» anlegen · Gruppe» unter den Treffern. Angelegt wird über denselben Rand (D-1171), danach
	// ist der neue Satz gewählt wie ein Treffer.*
	function fernAnlegen( dialog ) {
		var liste = dialog.querySelector( '.taxmod-browse-list' );
		var alt   = liste.querySelector( ':scope > .taxmod-browse-create' );

		if ( alt ) {
			alt.remove();
		}

		var wahl   = baumFuer;
		var muster = wahl ? wahl.getAttribute( 'data-browse-create' ) || '' : '';
		var wort   = dialog.querySelector( '.taxmod-browse-filter' ).value.trim();
		var klein  = wort.toLowerCase();
		var modus  = dialog.getAttribute( 'data-mode' );

		if ( muster === '' || wort === '' || modus === 'static' || modus === 'node' || wahl.getAttribute( 'data-browse-choose' ) === 'stock'
			|| Array.prototype.some.call( liste.querySelectorAll( '.taxmod-browse-record' ), function ( satz ) {
				return ( satz.getAttribute( 'data-taxmod-word' ) || '' ).trim().toLowerCase() === klein;
			} ) ) {
			return;
		}

		var knoten = dialog.querySelector( '.taxmod-browse-node.is-active' );
		var alle   = dialog.querySelectorAll( '.taxmod-browse-node' );

		// *Ein Baum mit nur einem Knoten braucht keine Wahl der Gruppe.*
		if ( ! knoten && alle.length === 1 ) {
			knoten = alle[ 0 ];
		}

		var worte = document.querySelector( '[data-record-create]' ) || worteTraeger( wahl );
		var knopf = document.createElement( 'button' );
		var ort   = knoten ? knoten.textContent.replace( /^[▸\s]+/, '' ).trim() : '';

		knopf.type = 'button';
		knopf.className = 'button taxmod-record-create taxmod-browse-create';
		knopf.textContent = '+ ' + ( muster.indexOf( '%s' ) >= 0 ? muster.replace( '%s', wort ) : muster + ' «' + wort + '»' ) + ( ort ? ' · ' + ort : '' );

		// Stefan 20.12.: with the module's mask the group is chosen there — creating always works, also without a hit in the tree.
		var maske = wahl.hasAttribute( 'data-browse-mask' );

		if ( maske ) {
			ort = '';
			knopf.textContent = '+ ' + ( muster.indexOf( '%s' ) >= 0 ? muster.replace( '%s', wort ) : muster + ' «' + wort + '»' );
		}

		if ( ! knoten && ! maske ) {
			knopf.disabled = true;
			knopf.title = worte ? worte.getAttribute( 'data-create-where' ) || '' : '';
		}

		knopf.addEventListener( 'click', function () {
			if ( maske ) {
				baumZu();
				maskeOeffnen( wahl, wort );

				return;
			}

			var adresse = worte ? worte.getAttribute( 'data-record-create' ) || '' : '';
			var daten   = new FormData();
			var id      = knoten.getAttribute( 'data-node' ) || '';

			if ( adresse === '' ) {
				return;
			}

			daten.append( 'node', id );
			daten.append( 'name', wort );
			knopf.disabled = true;
			dialog.setAttribute( 'aria-busy', 'true' );

			fetch( adresse, { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
				return antwort.json();
			} ).then( function ( antwort ) {
				dialog.removeAttribute( 'aria-busy' );

				if ( ! antwort || ! antwort.success ) {
					throw new Error( antwort && antwort.data && antwort.data.message ? antwort.data.message : '' );
				}

				// *Die gemerkten Sätze dieses Knotens kennen den neuen nicht.*
				Object.keys( baumSaetze ).forEach( function ( stelle ) {
					if ( stelle === id || stelle.indexOf( id + '&' ) === 0 || stelle.indexOf( id + '|' ) === 0 ) {
						delete baumSaetze[ stelle ];
					}
				} );

				var satz = document.createElement( 'button' );

				satz.type = 'button';
				satz.className = 'taxmod-record-hit taxmod-browse-record';
				satz.textContent = String( antwort.data.word );
				satz.setAttribute( 'data-taxmod-value', String( antwort.data.id ) );
				satz.setAttribute( 'data-taxmod-word', String( antwort.data.word ) );
				knopf.replaceWith( satz );
				baumGewaehlt( dialog, satz );
				baumUebernehmen( dialog );
			} ).catch( function ( fehler ) {
				var hinweis = document.createElement( 'span' );

				dialog.removeAttribute( 'aria-busy' );
				knopf.disabled = false;
				hinweis.className = 'taxmod-record-nohit taxmod-browse-create-failed';
				hinweis.textContent = ( fehler && fehler.message ) || ( worte && worte.getAttribute( 'data-save-failed' ) ) || '';
				liste.querySelectorAll( '.taxmod-browse-create-failed' ).forEach( function ( vorher ) {
					vorher.remove();
				} );
				knopf.after( hinweis );
			} );
		} );
		// *Oben, vor den Sätzen der Gruppe — unter einer langen Liste sah man ihn nicht.*
		liste.insertBefore( knopf, liste.firstChild );
	}

	// *Die bisherige Wahl steht sichtbar da: jeder Ast über ihr ist offen und zeigt ALLE seine Kinder, nicht nur den Weg — live 12.12.
	// (Stefan, Standard-Lagerort): unter «Regal 1 › Fach 3» stand nur der gewählte Platz, die Plätze daneben fehlten.*
	function wegAufklappen( knopf ) {
		var tiefe = parseInt( knopf.getAttribute( 'data-depth' ) || '0', 10 );
		var aeste = [];

		knopf.hidden = false;

		for ( var lauf = knopf.previousElementSibling; lauf && tiefe > 0; lauf = lauf.previousElementSibling ) {
			var eigene = parseInt( lauf.getAttribute( 'data-depth' ) || '0', 10 );

			if ( eigene < tiefe ) {
				aeste.push( lauf );
				tiefe = eigene;
			}
		}

		aeste.forEach( function ( ast ) {
			var astTiefe = parseInt( ast.getAttribute( 'data-depth' ) || '0', 10 );

			ast.hidden = false;
			ast.classList.add( 'is-open' );

			for ( var kind = ast.nextElementSibling; kind; kind = kind.nextElementSibling ) {
				var kindTiefe = parseInt( kind.getAttribute( 'data-depth' ) || '0', 10 );

				if ( kindTiefe <= astTiefe ) {
					break;
				}

				if ( kindTiefe === astTiefe + 1 ) {
					kind.hidden = false;
				}
			}
		} );
	}

	function satzWahlOeffnen( wurzel ) {
		var dialog = baumDialog();
		var wahl   = wurzel.querySelector( '.taxmod-chooser.taxmod-pick' );
		var titel  = wahl ? wahl.querySelector( '.taxmod-dialog-title' ) : null;
		var ok     = wahl ? wahl.querySelector( '.taxmod-dialog-ok' ) : null;
		var worte  = worteTraeger( wurzel );
		var reihen = satzWahlBaumReihen( wurzel );

		baumFuer = wurzel;
		// *Der nächste Satz-Wähler mit Adresse zeichnet seinen Baum neu — hier stand einer aus der Seite.*
		baumWurzel = null;
		baumPlatz( dialog, wurzel );
		dialog.setAttribute( 'data-mode', 'static' );
		dialog.hidden = false;
		dialog.querySelector( '.taxmod-browse-title' ).textContent = titel && ! titel.querySelector( '.taxmod-chooser-current' ) ? titel.textContent.trim()
			: ( worte ? worte.getAttribute( 'data-browse-title' ) || '' : '' );
		dialog.querySelector( '.taxmod-browse-chips' ).hidden = true;
		dialog.querySelector( '.taxmod-browse-filter' ).value = '';
		// *e2e 12.12. («Shop hinzufügen»): das Suchwort eines Moduls («Material oder Gruppe suchen …») passt nicht zu jeder Satzwahl —
		// hier das allgemeine des Baums, vom Träger des Wählers, wenn der Seitenträger es nicht kennt.*
		var suchwort = worte && worte.hasAttribute( 'data-node-filter' ) ? worte : document.querySelector( '.taxmod-pick-words[data-node-filter], [data-node-filter]' );

		dialog.querySelector( '.taxmod-browse-filter' ).placeholder = suchwort ? suchwort.getAttribute( 'data-node-filter' ) || '' : '';
		knotenZeichnen( dialog, reihen );

		// *Die bisherige Wahl steht markiert und sichtbar da, mit allen Ästen über ihr offen.*
		var gewaehlt = null;

		dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
		dialog.querySelectorAll( '.taxmod-browse-node' ).forEach( function ( knopf, i ) {
			if ( ! reihen[ i ].an ) {
				return;
			}

			wegAufklappen( knopf );
			knopf.classList.add( 'is-taken' );
			gewaehlt = gewaehlt || knopf;
		} );

		if ( gewaehlt && gewaehlt.scrollIntoView ) {
			gewaehlt.scrollIntoView( { block: 'center' } );
		}

		// Stefan 28.12.: *ein Klick auf einen Satz wählt ihn — kein «OK» danach; «Abbrechen» ist das ✕.*
		var fuss = dialog.querySelector( '.taxmod-browse-foot' );

		fuss.hidden = true;
		fuss.querySelector( '.taxmod-browse-ok' ).textContent = ( ok && ok.textContent.trim() ) || ( worte && worte.getAttribute( 'data-ok' ) ) || '\u2713';
		fuss.querySelector( '.taxmod-browse-also' ).hidden = true;
		dialog.querySelector( '.taxmod-browse-filter' ).focus();
	}

	// D-1619 F1, Stefan 01.12. 12:43 «nur einen Dialog … Der sollte überall gleich aussehen»: *auch die Wahl eines Knotens (Einfachauswahl
	// mit Baumsymbol, D-1163) öffnet den einen Baumdialog. Die Knoten stehen schon im Wähler (seine Radioknöpfe) — nichts wird geholt. Der
	// alte Dialog bleibt, wo kein Skript läuft (D-730); gewählt wird über denselben Radioknopf, also gilt alles, was an ihm hängt.*
	function knotenWahlReihen( wahl ) {
		var reihen = [];

		wahl.querySelectorAll( '.taxmod-chooser-tree .taxmod-tree-row' ).forEach( function ( zeile ) {
			var name  = zeile.querySelector( '.taxmod-tree-label' );
			var radio = zeile.querySelector( '.taxmod-chooser-row input[type="radio"]' );

			if ( ! name ) {
				return;
			}

			reihen.push( {
				id: radio ? radio.value : '',
				name: name.textContent.trim(),
				depth: parseInt( zeile.getAttribute( 'data-depth' ) || '0', 10 ),
				an: !! ( radio && radio.checked )
			} );
		} );

		return reihen;
	}

	function knotenWahlOeffnen( wahl ) {
		var dialog = baumDialog();
		var reihen = knotenWahlReihen( wahl );
		var titel  = wahl.querySelector( '.taxmod-dialog-title' );
		var ok     = wahl.querySelector( '.taxmod-dialog-ok' );
		var fuss   = dialog.querySelector( '.taxmod-browse-foot' );

		baumFuer = wahl;
		baumPlatz( dialog, wahl );
		// *Der nächste Satz-Wähler zeichnet seinen Baum neu — hier stand ein anderer.*
		baumWurzel = null;
		dialog.setAttribute( 'data-mode', 'node' );
		dialog.hidden = false;
		var worte  = worteTraeger( wahl );

		// *Ein Titel als Text (D-1436); wo der Kopf des alten Dialogs nur die Wahl zeigte, das Wort des Baumdialogs.*
		dialog.querySelector( '.taxmod-browse-title' ).textContent = titel && ! titel.querySelector( '.taxmod-chooser-current' ) ? titel.textContent.trim()
			: ( worte ? worte.getAttribute( 'data-browse-title' ) || '' : '' );
		dialog.querySelector( '.taxmod-browse-chips' ).hidden = true;
		dialog.querySelector( '.taxmod-browse-list' ).innerHTML = '';
		dialog.querySelector( '.taxmod-browse-filter' ).value = '';
		// *Live-Check F1: das Wort eines Moduls («Material oder Gruppe suchen …») passt nicht zur Knotenwahl.*
		dialog.querySelector( '.taxmod-browse-filter' ).placeholder = worte ? worte.getAttribute( 'data-node-filter' ) || '' : '';
		knotenZeichnen( dialog, reihen );

		dialog.querySelectorAll( '.taxmod-browse-node' ).forEach( function ( knopf, i ) {
			knopf.classList.toggle( 'is-fixed', reihen[ i ].id === '' );

			if ( ! reihen[ i ].an ) {
				return;
			}

			// *Die bisherige Wahl steht markiert und sichtbar da, mit allen Knoten über ihr.*
			knopf.classList.add( 'is-active' );
			wegAufklappen( knopf );
		} );

		var aktiv = dialog.querySelector( '.taxmod-browse-node.is-active' );

		// *Live-Check F1: in einer langen Liste (90 Bauformen) stand die Wahl ausser Sicht.*
		if ( aktiv && aktiv.scrollIntoView ) {
			aktiv.scrollIntoView( { block: 'center' } );
		}

		fuss.hidden = false;
		// *Das Wort des Wählers, sonst das der Seite; ohne beide ein Zeichen, kein Wort (AR-2).*
		fuss.querySelector( '.taxmod-browse-ok' ).textContent = ( ok && ok.textContent.trim() ) || ( worte && worte.getAttribute( 'data-ok' ) ) || '\u2713';
		fuss.querySelector( '.taxmod-browse-also' ).hidden = true;
		fuss.querySelector( '.taxmod-browse-ok' ).disabled = ! dialog.querySelector( '.taxmod-browse-node.is-active' );
		dialog.querySelector( '.taxmod-browse-filter' ).focus();
	}

	function knotenWahlKlick( dialog, ziel ) {
		if ( ziel.closest( '.taxmod-browse-ok' ) && baumFuer ) {
			var gewaehlt = dialog.querySelector( '.taxmod-browse-node.is-active' );
			var wahl     = baumFuer;
			var radio    = gewaehlt ? Array.prototype.find.call( wahl.querySelectorAll( '.taxmod-chooser-tree .taxmod-chooser-row input[type="radio"]' ), function ( r ) {
				return r.value === gewaehlt.getAttribute( 'data-node' );
			} ) : null;
			var schicken = baumAbschicken && baumAbschicken.wahl === wahl ? baumAbschicken : null;

			baumZu();

			if ( radio ) {
				radio.checked = true;

				// *Der Wähler zeigt seine Wahl im Öffner (D-1163) — wie bei einer Wahl, die ein Skript setzt.*
				var wort = radio.closest( '.taxmod-chooser-row' ).querySelector( '.taxmod-tree-label' );

				if ( wort ) {
					wahl.querySelectorAll( ':scope > .taxmod-dialog-open, .taxmod-chooser-current' ).forEach( function ( gezeigt ) {
						gezeigt.textContent = wort.textContent;
					} );
				}

				radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				window.taxmodWahlZeigen( wahl.closest( '.taxmod-record-pick' ) );
				baumAbschliessen( schicken );
			}

			return;
		}

		var knoten = ziel.closest( '.taxmod-browse-node' );

		if ( ! knoten ) {
			return;
		}

		var tiefe = parseInt( knoten.getAttribute( 'data-depth' ) || '0', 10 );
		var auf   = ! knoten.classList.contains( 'is-open' );

		knoten.classList.toggle( 'is-open', auf );

		for ( var lauf = knoten.nextElementSibling; lauf && parseInt( lauf.getAttribute( 'data-depth' ) || '0', 10 ) > tiefe; lauf = lauf.nextElementSibling ) {
			lauf.hidden = auf ? parseInt( lauf.getAttribute( 'data-depth' ) || '0', 10 ) !== tiefe + 1 : true;

			if ( ! auf ) {
				lauf.classList.remove( 'is-open' );
			}
		}

		// *Ein Knoten, den das Feld nicht anbietet, gliedert nur — er klappt, wird aber nicht gewählt.*
		if ( knoten.classList.contains( 'is-fixed' ) ) {
			return;
		}

		dialog.querySelectorAll( '.taxmod-browse-node.is-active' ).forEach( function ( alt ) {
			alt.classList.remove( 'is-active' );
		} );
		knoten.classList.add( 'is-active' );
		dialog.querySelector( '.taxmod-browse-ok' ).disabled = false;
	}

	// *Vor dem alten Dialog: geht sein Schalter auf (Klick aufs Feld, aufs Baumsymbol oder die Leertaste), öffnet stattdessen der eine
	// Baumdialog. Die übrigen Zuhörer des Schalters (Merken, Fokus) erfahren nichts, denn ihr Dialog bleibt zu.*
	document.addEventListener( 'change', function ( ereignis ) {
		var schalter = ereignis.target instanceof HTMLInputElement && ereignis.target.classList.contains( 'taxmod-dialog-switch' ) ? ereignis.target : null;

		// *F23 (Stefan 19.12.): ein Wähler in einem Mehrfeld-Dialog öffnet keinen zweiten Dialog — sein Baum steht dort (D-1747, D-1467).*
		// Stefan 28.12. («Das ist auch wieder nicht der Standardbaum»): *ein Wähler mit Sätzen in der Seite zeigt dort den einen Baum
		// inline (baumPlatz) — nicht mehr den alten Satzdialog mit Liste unter dem Baum.*
		if ( schalter && schalter.parentNode && schalter.parentNode.closest && schalter.parentNode.closest( '.taxmod-dialog-panel' ) ) {
			var drinnen = schalter.checked ? satzWahlStatisch( schalter ) : null;

			if ( drinnen ) {
				schalter.checked = false;
				ereignis.stopPropagation();
				satzWahlOeffnen( drinnen );
			}

			return;
		}

		if ( schalter && einzigerWaehlerOeffnen( schalter ) ) {
			ereignis.stopImmediatePropagation();

			return;
		}

		var statisch = schalter && schalter.checked ? satzWahlStatisch( schalter ) : null;

		if ( statisch ) {
			schalter.checked = false;
			ereignis.stopPropagation();
			satzWahlOeffnen( statisch );

			return;
		}

		var wahl     = schalter && schalter.checked ? schalter.closest( '.taxmod-chooser.taxmod-pick' ) : null;

		if ( ! wahl || schalter.parentNode !== wahl || wahl.closest( '.taxmod-shared-pick' ) || ! wahl.querySelector( '.taxmod-chooser-tree .taxmod-chooser-row input[type="radio"]' ) ) {
			return;
		}

		schalter.checked = false;
		ereignis.stopPropagation();
		knotenWahlOeffnen( wahl );
	}, true );

	document.addEventListener( 'keydown', function ( ereignis ) {
		var dialog = document.querySelector( '.taxmod-browse' );

		// *Live-Check 02.12.: Escape schliesst nur den Baumdialog, nicht den Dialog darunter, aus dem er geöffnet wurde — darum vor
		// allen anderen Zuhörern (Einfangen), die ihn sonst als oberste Ebene schlössen.*
		if ( ereignis.key === 'Escape' && dialog && ! dialog.hidden ) {
			ereignis.preventDefault();
			ereignis.stopImmediatePropagation();
			baumZu();
		}
	}, true );

	// *Die Tastatur im Baum eines Wählers mit Sätzen in der Seite (wie D-1488 im alten Dialog): Pfeile wandern über die sichtbaren Sätze
	// und «+ anlegen», Enter nimmt den markierten (oder den einzigen) — derselbe Weg wie ein Klick.*
	document.addEventListener( 'keydown', function ( ereignis ) {
		var feld   = ereignis.target instanceof HTMLInputElement && ereignis.target.classList.contains( 'taxmod-browse-filter' ) ? ereignis.target : null;
		var dialog = feld ? feld.closest( '.taxmod-browse' ) : null;

		if ( ! dialog || dialog.getAttribute( 'data-mode' ) !== 'static' || [ 'ArrowDown', 'ArrowUp', 'Enter' ].indexOf( ereignis.key ) < 0 ) {
			return;
		}

		var zeilen = Array.prototype.filter.call( dialog.querySelectorAll( '.taxmod-browse-nodes .taxmod-browse-record, .taxmod-browse-list .taxmod-browse-create' ), function ( zeile ) {
			return ! zeile.hidden && ! zeile.disabled;
		} );
		var jetzt  = zeilen.indexOf( dialog.querySelector( '.taxmod-browse-nodes .is-current, .taxmod-browse-list .is-current' ) );

		ereignis.preventDefault();

		if ( ereignis.key !== 'Enter' ) {
			var weiter = ereignis.key === 'ArrowDown' ? jetzt + 1 : jetzt - 1;

			markeSetzen( dialog, zeilen[ Math.max( 0, Math.min( zeilen.length - 1, weiter ) ) ] || null );

			return;
		}

		var ziel = jetzt >= 0 ? zeilen[ jetzt ] : ( zeilen.length === 1 ? zeilen[ 0 ] : null );

		if ( ziel ) {
			ziel.click();
		}
	} );

	// ⚠️ **Der Mülleimer an einer gesetzten Referenz** (D-851) — *sein Wort: «bei den referenzen könnte höchstens delete stehen und dann eine
	// neue wahl ermöglichen». Er wählt «nichts» (der leere Knopf des Dialogs) und gibt Suchfeld und Öffner wieder frei; gespeichert wird mit
	// der Seite.*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-clear' ) : null;
		var wahl  = knopf ? knopf.closest( '.taxmod-record-pick' ) : null;

		if ( ! wahl ) {
			return;
		}

		ereignis.preventDefault();

		var leer = wahl.querySelector( 'input[type="radio"][value=""]' );

		if ( leer ) {
			leer.checked = true;
			// *F54 (Stefan 19.12.): gesetzt per Skript, ohne «change» — «Speichern» blieb grau und das Entfernen ging verloren. Wie eine Wahl aus der
			// Schnellsuche meldet es sich als Wahl (save-state.js, live.js); `cleared` sagt, dass es «nichts» war.*
			leer.dispatchEvent( new CustomEvent( 'taxmod-record-picked', { bubbles: true, detail: { cleared: true } } ) );

			// *Ohne Speichern-Knopf wird das Entfernen sofort geschrieben (D-860).*
			if ( autosaveAn( leer ) ) {
				autosaveSchicken( leer, true );
			}
		}

		var oeffner = wahl.querySelector( '.taxmod-dialog-open, .taxmod-record-dialog-open' );
		var feld    = wahl.querySelector( '.taxmod-record-quick' );

		if ( oeffner ) {
			oeffner.textContent = '—';
			// *Ohne Wahl steht bei der Serversuche nur das Suchfeld (D-958).*
			oeffner.hidden = wahl.classList.contains( 'taxmod-record-remote' );
		}

		wahl.classList.remove( 'taxmod-record-taken' );

		// *Bei der Serversuche bleibt der Mülleimer im Markup, nur verborgen — die nächste Wahl braucht ihn wieder (D-1011).*
		// *Der Mülleimer bleibt im Markup, nur verborgen — die nächste Wahl braucht ihn wieder (D-1011, D-1138).*
		knopf.hidden = true;

		wahl.querySelectorAll( '.taxmod-record-browse' ).forEach( function ( baum ) {
			baum.hidden = false;
		} );

		if ( feld ) {
			feld.hidden = false;
			feld.focus();

			// D-1590 (3): *geleert, öffnet die Suche mit den Chips des vorigen Satzes und fragt gleich.*
			if ( wahl.classList.contains( 'taxmod-record-remote' ) && chipsVon( wahl ).length ) {
				chipsZeigen( wahl, feld );
				fernTreffer( feld, wahl );
			}
		}
	} );

	// ⚠️ **Jeder Symbolknopf zeigt beim Darüberfahren seinen Namen** (D-847) — sein Wort: «Tooltip knopf beschreibung/name». *Die Knöpfe aus
	// {@see ControlMarkup} tragen ihn schon; hier bekommen ihn auch die von Hand gebauten und die aus Vorlagen eingefügten, aus dem Namen
	// ihres Symbols — beim ersten Darüberfahren, also auch für später eingefügte.*
	document.addEventListener( 'mouseover', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-icon-button' ) : null;

		if ( ! knopf || knopf.hasAttribute( 'title' ) ) {
			return;
		}

		var benannt = knopf.querySelector( '[aria-label]' );
		var name    = benannt ? benannt.getAttribute( 'aria-label' ) : '';

		if ( name ) {
			knopf.setAttribute( 'title', name );
		}
	} );


	// *Enter im Eingabefeld übernimmt den Wert, statt die Seite abzuschicken.*
	document.addEventListener( 'keydown', function ( ereignis ) {
		var feld = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-value-new' ) : null;

		if ( ! feld || ereignis.key !== 'Enter' ) {
			return;
		}

		ereignis.preventDefault();
		wertHinzufuegen( feld.closest( '.taxmod-value-picker' ) );
	} );

	// ⚠️ **Hinzufügen und Entfernen in einer Auswahlliste** (D-799) — sein Wort: «select unit and press add, added showing up in a list
	// and can be removed again». *Hinzufügen legt eine Zeile mit verborgener 1 an und nimmt den Eintrag aus dem Auswahlfeld; Entfernen setzt
	// die verborgene 0, blendet die Zeile aus und gibt den Eintrag dem Auswahlfeld zurück. Gespeichert wird mit der Seite.*
	document.addEventListener( 'click', function ( ereignis ) {
		var ziel = ereignis.target instanceof Element ? ereignis.target : null;
		var dazu = ziel ? ziel.closest( '.taxmod-list-add' ) : null;
		var weg  = ziel ? ziel.closest( '.taxmod-list-remove' ) : null;

		if ( ! dazu && ! weg ) {
			return;
		}

		ereignis.preventDefault();

		var waehler = ( dazu || weg ).closest( '.taxmod-switch-picker' );
		var liste   = waehler ? waehler.querySelector( '.taxmod-switch-cascade' ) : null;
		var auswahl = waehler ? waehler.querySelector( '.taxmod-switch-candidates' ) : null;

		if ( ! liste || ! auswahl ) {
			return;
		}

		if ( dazu ) {
			var eintrag = auswahl.options[ auswahl.selectedIndex ];

			if ( ! eintrag || eintrag.value === '' ) {
				return;
			}

			var zeile = document.createElement( 'li' );
			var mitglied = document.createElement( 'input' );
			var name = document.createElement( 'span' );
			var entfernen = document.createElement( 'button' );

			zeile.className = 'taxmod-switch-chosen';
			zeile.setAttribute( 'data-taxmod-id', eintrag.value );
			mitglied.type = 'hidden';
			mitglied.className = 'taxmod-switch-member';
			mitglied.name = auswahl.name.replace( /\[add\]$/, '[' + eintrag.value + ']' );
			mitglied.value = '1';

			if ( auswahl.getAttribute( 'form' ) ) {
				mitglied.setAttribute( 'form', auswahl.getAttribute( 'form' ) );
			}

			name.className = 'taxmod-switch-name';
			name.textContent = eintrag.textContent;
			entfernen.type = 'button';
			entfernen.className = 'button taxmod-icon-button taxmod-list-remove';
			entfernen.style.color = '#b32d2e';
			// *Löschen ist immer der Mülleimer (D-828).*
			entfernen.innerHTML = '<span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"></span>';
			entfernen.querySelector( '.screen-reader-text' ).textContent = eintrag.textContent;

			zeile.appendChild( mitglied );
			zeile.appendChild( name );
			zeile.appendChild( entfernen );
			liste.appendChild( zeile );
			eintrag.remove();
			auswahl.value = '';
			auswahlZustand( auswahl );
			mitglied.dispatchEvent( new Event( 'change', { bubbles: true } ) );

			return;
		}

		var weggenommen = weg.closest( 'li' );
		var feld = weggenommen ? weggenommen.querySelector( '.taxmod-switch-member' ) : null;

		if ( ! weggenommen || ! feld ) {
			return;
		}

		feld.value = '0';
		weggenommen.hidden = true;
		weggenommen.classList.remove( 'taxmod-switch-chosen' );

		var zurueck = document.createElement( 'option' );

		zurueck.value = weggenommen.getAttribute( 'data-taxmod-id' ) || '';
		zurueck.textContent = ( weggenommen.querySelector( '.taxmod-switch-name' ) || weggenommen ).textContent;
		auswahl.appendChild( zurueck );
		auswahlZustand( auswahl );
		feld.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );

	// ⚠️ **Die Pfeile einer geordneten Schalterliste** (D-794) — sein Wort: «more ordered by arrows». *Eine gewählte Zeile tauscht mit
	// ihrer gewählten Nachbarin; danach werden die verborgenen Stellen der Reihe nach neu gezählt und mit der Seite gespeichert.*
	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-list-move, .taxmod-title-picture' ) : null;

		if ( ! knopf ) {
			return;
		}

		ereignis.preventDefault();

		if ( knopf.classList.contains( 'taxmod-title-picture' ) ) {
			knopf.setAttribute( 'data-taxmod-move', 'top' );
		}

		var zeile = knopf.closest( 'li' );
		var liste = zeile ? zeile.parentElement : null;

		if ( ! liste ) {
			return;
		}

		if ( knopf.getAttribute( 'data-taxmod-move' ) === 'top' ) {
			var erste = liste.querySelector( 'li.taxmod-switch-chosen' );

			if ( erste && erste !== zeile ) {
				liste.insertBefore( zeile, erste );
			}
		} else if ( knopf.getAttribute( 'data-taxmod-move' ) === 'up' ) {
			var davor = zeile.previousElementSibling;

			if ( davor && davor.classList.contains( 'taxmod-switch-chosen' ) ) {
				liste.insertBefore( zeile, davor );
			}
		} else {
			var danach = zeile.nextElementSibling;

			if ( danach && danach.classList.contains( 'taxmod-switch-chosen' ) ) {
				liste.insertBefore( danach, zeile );
			}
		}

		var gewaehlte = liste.querySelectorAll( 'li.taxmod-switch-chosen' );

		gewaehlte.forEach( function ( eintrag, stelle ) {
			var feld = eintrag.querySelector( '.taxmod-setting-list-position' );

			if ( feld ) {
				feld.value = String( stelle );
			}

			// *Wie in den Feldzeilen: der erste kann nicht höher, der letzte nicht tiefer.*
			eintrag.querySelectorAll( '.taxmod-list-move' ).forEach( function ( pfeil ) {
				var gesperrt = pfeil.getAttribute( 'data-taxmod-move' ) === 'up' ? stelle === 0 : stelle === gewaehlte.length - 1;

				pfeil.disabled = gesperrt;
				pfeil.style.opacity = gesperrt ? '.35' : '';
			} );
		} );

		titelSterne( liste );
		listeGeaendert( liste );

		if ( ! knopf.disabled ) {
			knopf.focus();
		}
	} );

	// ⚠️ **Ein Knoten im Baum des Satzdialogs zeigt rechts seine Sätze** (D-805) — sein Wort: «show the tree select a node and then see a
	// list of datasets to select from in a list». *Gezeigt werden die Gruppe des Knotens und die aller Knoten darunter — erkannt an der
	// Tiefe: nach dem Knoten, bis eine Gruppe nicht mehr tiefer liegt. Das Auf- und Zuklappen des Astes macht der Browser selbst.*
	document.addEventListener( 'click', function ( ereignis ) {
		var name = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-node' ) : null;
		var baum = name ? name.closest( '.taxmod-record-tree' ) : null;

		if ( ! baum ) {
			return;
		}

		knotenZeigen( baum, name );
	} );

	// ⚠️ **Rechts nur die Sätze des links gewählten Knotens** (D-1164) — sein Wort am 2026-11-04: «normal rechts nur auflistung und baum
	// links mit unterknoten». *Bis dahin zeigte ein Knoten auch die Gruppen aller Knoten darunter, und beim Öffnen standen alle da.*
	function knotenZeigen( baum, name ) {
		var nummer = name.getAttribute( 'data-taxmod-group' );

		baum.querySelectorAll( '.taxmod-record-node.is-active' ).forEach( function ( alt ) {
			alt.classList.remove( 'is-active' );
		} );
		name.classList.add( 'is-active' );

		baum.querySelectorAll( '.taxmod-record-group' ).forEach( function ( gruppe ) {
			gruppe.classList.toggle( 'taxmod-record-group-off', gruppe.getAttribute( 'data-taxmod-group' ) !== nummer );
		} );
	}

	// *Beim Öffnen steht der Knoten der Wahl schon gewählt da, ohne Wahl der erste mit Sätzen — nicht die ganze Liste.*
	window.taxmodKnotenVorwaehlen = function ( wurzel ) {
		if ( ! wurzel ) {
			return;
		}

		wurzel.querySelectorAll( '.taxmod-record-tree' ).forEach( function ( baum ) {
			if ( baum.querySelector( '.taxmod-record-node.is-active' ) || baum.querySelector( '.taxmod-record-notree' ) || baum.classList.contains( 'taxmod-record-notree' ) ) {
				return;
			}

			// Gesamttest 2.0 (26.12., «Neuer Auftrag» › Revision): typed right after opening, the hits showed and then went away. The
			// switch preselects after `setTimeout( 0 )`, but the focus is already in the search — the late preselect hid every group but
			// the first one over the hits. While the search holds words, the search decides what is shown.
			var suche = baum.querySelector( '.taxmod-record-search' );

			if ( suche && suchwoerter( suche.value ).length > 0 ) {
				return;
			}

			var an     = baum.querySelector( '.taxmod-record-group input[type="radio"]:checked' );
			var gruppe = an && an.value !== '' ? an.closest( '.taxmod-record-group' ) : null;

			gruppe = gruppe || Array.prototype.find.call( baum.querySelectorAll( '.taxmod-record-group' ), function ( g ) {
				return !! g.querySelector( '.taxmod-record-choice' );
			} );

			var name = gruppe ? baum.querySelector( '.taxmod-record-node[data-taxmod-group="' + gruppe.getAttribute( 'data-taxmod-group' ) + '"]' ) : null;

			if ( name ) {
				knotenZeigen( baum, name );
			}
		} );
	};

	// ⚠️ **Der Baum lässt sich ausschalten** (D-805) — sein Wort: «can be switched on and off». *Aus: nur die Liste, alle Gruppen.*
	document.addEventListener( 'change', function ( ereignis ) {
		var schalter = ereignis.target;

		if ( ! ( schalter instanceof HTMLInputElement ) || ! schalter.classList.contains( 'taxmod-record-treetoggle' ) ) {
			return;
		}

		var baum = schalter.closest( '.taxmod-record-tree' );

		if ( ! baum ) {
			return;
		}

		baum.classList.toggle( 'taxmod-record-notree', ! schalter.checked );

		if ( schalter.checked && window.taxmodKnotenVorwaehlen ) {
			window.taxmodKnotenVorwaehlen( baum.parentNode );
		}

		if ( ! schalter.checked ) {
			baum.querySelectorAll( '.taxmod-record-group-off' ).forEach( function ( gruppe ) {
				gruppe.classList.remove( 'taxmod-record-group-off' );
			} );
			baum.querySelectorAll( '.taxmod-record-node.is-active' ).forEach( function ( alt ) {
				alt.classList.remove( 'is-active' );
			} );
		}
	} );

	// *Enter in der Suche schickt nichts ab.*
	document.addEventListener( 'keydown', function ( ereignis ) {
		if ( ereignis.key === 'Enter' && ereignis.target instanceof HTMLInputElement && ereignis.target.classList.contains( 'taxmod-record-search' ) ) {
			ereignis.preventDefault();
		}
	} );

	// ⚠️ **Ein neuer Satz direkt im Dialog** (D-1171) — sein Wort: «man soll auch eine neue eingeben können zum beispiel in bauteil».
	// *Name tippen, «Anlegen» oder Enter: der Server legt den Satz am Knoten der Gruppe an, er steht in der Liste und ist gewählt — wie ein
	// Klick auf einen vorhandenen. Gespeichert wird die Wahl wie jede andere mit «OK»; der Satz selbst ist schon da und lässt sich auf
	// seiner Seite ergänzen oder löschen.*
	// D-1755 (Stefan 12.12. «ein Plus an erweiterbaren Listen»): «+» beside a choice list opens a name field in place — no dialog in a
	// dialog (D-1747). «Anlegen» or Enter creates the value in the list, adds it to the select and chooses it; Escape closes the field.
	function listeWaechst( huelle ) {
		var feld    = huelle.querySelector( '.taxmod-choice-new-name' );
		var auswahl = huelle.querySelector( 'select' );
		var name    = feld ? feld.value.trim() : '';
		var worte   = worteTraeger();

		if ( ! feld || ! auswahl || name === '' || huelle.classList.contains( 'is-busy' ) ) {
			return;
		}

		var daten = new FormData();

		daten.append( 'node', huelle.getAttribute( 'data-taxmod-grow' ) || '' );
		daten.append( 'field', huelle.getAttribute( 'data-taxmod-grow-field' ) || '' );
		daten.append( 'name', name );
		huelle.classList.add( 'is-busy' );

		fetch( huelle.getAttribute( 'data-taxmod-grow-url' ) || '', { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
			return antwort.json();
		} ).then( function ( antwort ) {
			huelle.classList.remove( 'is-busy' );

			if ( ! antwort || ! antwort.success ) {
				taxmodSayBad( antwort && antwort.data && antwort.data.message ? antwort.data.message : ( worte ? worte.getAttribute( 'data-save-failed' ) || '' : '' ) );

				return;
			}

			var wert   = String( antwort.data.id );
			var option = Array.prototype.find.call( auswahl.options, function ( o ) { return o.value === wert; } );

			if ( ! option ) {
				option = new Option( String( antwort.data.word ), wert );
				auswahl.add( option );
			}

			auswahl.disabled = false;
			auswahl.classList.remove( 'taxmod-grey-when-disabled' );
			auswahl.value = wert;
			auswahl.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			listeWaechstZu( huelle );
		} ).catch( function () {
			huelle.classList.remove( 'is-busy' );
			taxmodSayBad( worte ? worte.getAttribute( 'data-save-failed' ) || '' : '' );
		} );
	}

	function listeWaechstZu( huelle ) {
		var platz = huelle.querySelector( '.taxmod-choice-new' );
		var feld  = huelle.querySelector( '.taxmod-choice-new-name' );

		if ( platz ) {
			platz.hidden = true;
		}

		if ( feld ) {
			feld.value = '';
		}

		var plus = huelle.querySelector( '.taxmod-choice-add' );

		if ( plus ) {
			plus.focus();
		}
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var ziel   = ereignis.target instanceof Element ? ereignis.target : null;
		var huelle = ziel ? ziel.closest( '.taxmod-choice-grows' ) : null;

		if ( ! huelle ) {
			return;
		}

		if ( ziel.closest( '.taxmod-choice-add' ) ) {
			ereignis.preventDefault();
			var platz = huelle.querySelector( '.taxmod-choice-new' );

			if ( platz ) {
				platz.hidden = ! platz.hidden;

				if ( ! platz.hidden ) {
					platz.querySelector( '.taxmod-choice-new-name' ).focus();
				}
			}
		} else if ( ziel.closest( '.taxmod-choice-new-go' ) ) {
			ereignis.preventDefault();
			listeWaechst( huelle );
		} else if ( ziel.closest( '.taxmod-choice-new-cancel' ) ) {
			ereignis.preventDefault();
			listeWaechstZu( huelle );
		}
	} );

	document.addEventListener( 'keydown', function ( ereignis ) {
		var ziel   = ereignis.target instanceof Element ? ereignis.target : null;
		var huelle = ziel && ziel.classList.contains( 'taxmod-choice-new-name' ) ? ziel.closest( '.taxmod-choice-grows' ) : null;

		if ( ! huelle ) {
			return;
		}

		if ( ereignis.key === 'Enter' ) {
			ereignis.preventDefault();
			listeWaechst( huelle );
		} else if ( ereignis.key === 'Escape' ) {
			ereignis.preventDefault();
			ereignis.stopPropagation();
			listeWaechstZu( huelle );
		}
	} );

	function neuAnlegen( platz, name ) {
		var baum    = platz ? platz.closest( '.taxmod-record-tree' ) : null;
		// *Die Adresse steht am Wortträger der Seite oder, in einem Modul, an einem eigenen (D-1182).*
		var worte   = document.querySelector( '[data-record-create]' ) || worteTraeger();
		var adresse = worte ? worte.getAttribute( 'data-record-create' ) || '' : '';

		name = name.trim();

		if ( ! baum || adresse === '' || name === '' || platz.classList.contains( 'is-busy' ) ) {
			return Promise.resolve( null );
		}

		var vorbild = baum.querySelector( '.taxmod-record-list input[type="radio"], .taxmod-record-list input[type="checkbox"]' );
		var daten   = new FormData();

		daten.append( 'node', platz.getAttribute( 'data-taxmod-node' ) || '' );
		daten.append( 'name', name );
		platz.classList.add( 'is-busy' );
		baum.classList.add( 'is-busy' );

		return fetch( adresse, { method: 'POST', body: daten, credentials: 'same-origin' } ).then( function ( antwort ) {
			return antwort.json();
		} ).then( function ( antwort ) {
			platz.classList.remove( 'is-busy' );
			baum.classList.remove( 'is-busy' );

			if ( ! antwort || ! antwort.success || ! vorbild ) {
				taxmodSayBad( antwort && antwort.data && antwort.data.message ? antwort.data.message : ( worte.getAttribute( 'data-save-failed' ) || '' ) );

				return null;
			}

			var knopf = vorbild.cloneNode( false );
			var huelle = document.createElement( 'label' );

			knopf.value   = String( antwort.data.id );
			knopf.checked = true;
			huelle.className = 'taxmod-record-choice';
			huelle.setAttribute( 'data-taxmod-search', String( antwort.data.word ).toLowerCase() );
			huelle.appendChild( knopf );
			huelle.appendChild( document.createTextNode( ' ' + antwort.data.word ) );
			platz.parentNode.insertBefore( huelle, platz );

			var suche = baum.querySelector( '.taxmod-record-search' );

			if ( suche ) {
				suche.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}

			knopf.dispatchEvent( new Event( 'change', { bubbles: true } ) );

			return knopf.value;
		} ).catch( function () {
			platz.classList.remove( 'is-busy' );
			baum.classList.remove( 'is-busy' );
			taxmodSayBad( worte.getAttribute( 'data-save-failed' ) || '' );

			return null;
		} );
	}

	// ⚠️ **«+ «Wort» anlegen» statt der Zeile «New here …»** (D-1488) — sein Wort 19.11. 20:48 «neuer hersteller ?», 20:57 «Neuanlage
	// manufacturer nicht möglich». *Getippt wird in die Suche; hat kein Satz genau dieses Wort (Gross/klein egal, ohne Ränder), steht
	// unter den Treffern ein Knopf, der es am Zielknoten anlegt (D-1477: der erste Ast mit Anlegen). Wo der Server kein Anlegen erlaubt,
	// gibt es keinen Ast mit Anlegen — und keinen Knopf.*
	function anlegenZeigen( baum ) {
		var suche = baum.querySelector( '.taxmod-record-search' );
		var platz = baum.querySelector( '.taxmod-record-new' );
		var liste = baum.querySelector( '.taxmod-record-list' );

		if ( ! suche || ! platz || ! liste ) {
			return;
		}

		var knopf = liste.querySelector( ':scope > .taxmod-record-create' );
		var wort  = suche.value.trim();
		var klein = wort.toLowerCase();
		var genau = klein === '' || Array.prototype.some.call( baum.querySelectorAll( '.taxmod-record-choice' ), function ( wahl ) {
			return wahl.textContent.trim().toLowerCase() === klein;
		} );

		if ( ! knopf ) {
			var tat = platz.querySelector( '.taxmod-record-new-go' );

			knopf = document.createElement( 'button' );
			knopf.type = 'button';
			knopf.className = 'button taxmod-record-create';
			knopf.setAttribute( 'data-taxmod-word', tat ? tat.textContent : '' );
			liste.appendChild( knopf );
		}

		knopf.hidden = genau;
		var muster = knopf.getAttribute( 'data-taxmod-word' ) || '';

		knopf.textContent = '+ ' + ( muster.indexOf( '%s' ) >= 0 ? muster.replace( '%s', wort ) : muster + ' «' + wort + '»' );
	}

	document.addEventListener( 'input', function ( ereignis ) {
		var feld = ereignis.target;
		var baum = feld instanceof HTMLInputElement && feld.classList.contains( 'taxmod-record-search' ) ? feld.closest( '.taxmod-record-tree' ) : null;

		if ( baum ) {
			anlegenZeigen( baum );
			markeSetzen( baum, null );
		}
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( '.taxmod-record-create' ) : null;
		var baum  = knopf ? knopf.closest( '.taxmod-record-tree' ) : null;
		var suche = baum ? baum.querySelector( '.taxmod-record-search' ) : null;

		if ( suche ) {
			ereignis.preventDefault();
			neuAnlegen( baum.querySelector( '.taxmod-record-new' ), suche.value );
		}
	} );

	// ⚠️ **Die Tastatur in einem Wähler** (D-1488): *Pfeile wandern über die sichtbaren Zeilen und den Anlegen-Knopf, Enter nimmt die
	// markierte (oder die einzige), Escape schliesst — das schon oben über `topmost()`.*
	var ZEILEN = '.taxmod-record-choice, .taxmod-record-create, .taxmod-chooser-row';

	function markeSetzen( kasten, zeile ) {
		kasten.querySelectorAll( '.is-current' ).forEach( function ( alt ) {
			alt.classList.remove( 'is-current' );
		} );

		if ( zeile ) {
			zeile.classList.add( 'is-current' );
			zeile.scrollIntoView( { block: 'nearest' } );
		}
	}

	document.addEventListener( 'keydown', function ( ereignis ) {
		var feld = ereignis.target;

		if ( ! ( feld instanceof HTMLInputElement ) || ! ( feld.classList.contains( 'taxmod-record-search' ) || feld.classList.contains( 'taxmod-tree-filter' ) ) ) {
			return;
		}

		if ( [ 'ArrowDown', 'ArrowUp', 'Enter' ].indexOf( ereignis.key ) < 0 ) {
			return;
		}

		var kasten = feld.closest( '.taxmod-dialog-panel' ) || feld.closest( '.taxmod-record-tree' );

		if ( ! kasten ) {
			return;
		}

		var zeilen = Array.prototype.filter.call( kasten.querySelectorAll( ZEILEN ), function ( zeile ) {
			var leer = zeile.querySelector( 'input[value=""]' );

			// *Beim Suchen ist «—» kein Treffer.*
			return zeile.offsetParent !== null && ! zeile.hidden && ! ( leer && feld.value.trim() !== '' );
		} );
		var jetzt  = zeilen.indexOf( kasten.querySelector( '.is-current' ) );

		ereignis.preventDefault();

		if ( ereignis.key !== 'Enter' ) {
			var weiter = ereignis.key === 'ArrowDown' ? jetzt + 1 : jetzt - 1;

			markeSetzen( kasten, zeilen[ Math.max( 0, Math.min( zeilen.length - 1, weiter ) ) ] || null );

			return;
		}

		var ziel = jetzt >= 0 ? zeilen[ jetzt ] : ( zeilen.length === 1 ? zeilen[ 0 ] : null );

		if ( ! ziel ) {
			return;
		}

		var knopf = ziel.classList.contains( 'taxmod-record-create' ) ? ziel : ziel.querySelector( 'input' );

		if ( knopf ) {
			var schon = knopf.checked === true;

			knopf.click();

			// *Die schon gewählte Zeile ändert nichts — geschlossen wird trotzdem.*
			if ( schon ) {
				knopf.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		}
	} );

	// ⚠️ *Ein Wähler, der im Dialog unter seinem Feld steht (D-1467), schliesst nach einer Einzelwahl wie eine Auswahlliste (D-1488);
	// seine Fussleiste ist ausgeblendet, «OK» ist die Wahl selbst.*
	document.addEventListener( 'change', function ( ereignis ) {
		var knopf   = ereignis.target;
		var chooser = knopf instanceof HTMLInputElement && knopf.type === 'radio' ? knopf.closest( '.taxmod-chooser' ) : null;
		var drin    = chooser && chooser.parentElement ? chooser.parentElement.closest( '.taxmod-dialog-panel' ) : null;
		var schalter = drin ? chooser.querySelector( ':scope > .taxmod-dialog-switch' ) : null;

		// *Ein Baum, der mit seinem Dialog offen steht (baumGleichOffen), bleibt offen.*
		if ( schalter && schalter.checked && ! chooser.hasAttribute( 'data-taxmod-stays-open' ) ) {
			window.setTimeout( function () {
				schalter.checked = false;
				schalter.focus();
			}, 0 );
		}
	} );

	// ⚠️ **Ein mitlaufender waagerechter Balken unter jeder breiten Satztabelle** (D-807) — sein Befund: «no scrollbar, and records are
	// shrinked to size of the page». *Der echte Balken des Satzformulars liegt am Ende einer langen Tabelle; dieser steht unten am Fenster,
	// solange die Tabelle im Blick ist, und rollt dasselbe.*
	function balkenAnlegen() {
		document.querySelectorAll( '.taxmod-records-block .taxmod-record-form' ).forEach( function ( formular ) {
			var balken = formular.nextElementSibling && formular.nextElementSibling.classList.contains( 'taxmod-hscroll' ) ? formular.nextElementSibling : null;

			if ( formular.scrollWidth <= formular.clientWidth + 1 ) {
				if ( balken ) {
					balken.hidden = true;
				}

				return;
			}

			if ( ! balken ) {
				balken = document.createElement( 'div' );
				balken.className = 'taxmod-hscroll';
				balken.appendChild( document.createElement( 'div' ) );
				formular.parentNode.insertBefore( balken, formular.nextSibling );

				var gerade = false;

				balken.addEventListener( 'scroll', function () {
					if ( gerade ) {
						gerade = false;

						return;
					}

					gerade = true;
					formular.scrollLeft = balken.scrollLeft;
				}, { passive: true } );
				formular.addEventListener( 'scroll', function () {
					if ( gerade ) {
						gerade = false;

						return;
					}

					gerade = true;
					balken.scrollLeft = formular.scrollLeft;
				}, { passive: true } );
			}

			balken.hidden = false;
			balken.style.width = formular.clientWidth + 'px';
			balken.firstChild.style.width = formular.scrollWidth + 'px';
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', balkenAnlegen );
	} else {
		balkenAnlegen();
	}

	window.addEventListener( 'resize', balkenAnlegen );

} )();

/**
 * Die Zeilen der geerbten Felder, auf Wunsch nachgeladen (D-871) — sein Wort: «nachladen bauen».
 *
 * ⚠️ *Ohne Skript lädt der Knopf die Seite mit dem Merker neu; mit Skript holt er nur die Zeilen und setzt sie an seine Stelle. Scheitert
 * der Abruf, geht der Knopf seinen Link — derselbe Rückfall wie beim Einstellungsbereich.*
 */
( function () {
	'use strict';

	// *Stefan 19.12.: «geerbtes Feld ausblenden … minimiert dann wieder die Feldliste». The rows came by script, so the address and the page's
	// own forms still said «inherited shut» — every act from them shut the list again. Now both say «shown», as the link would have (D-871).*
	function gezeigtMerken( knoten ) {
		var adresse;

		// Only the forms of this node: the merker means nothing on another one (backTo drops it there too).
		document.querySelectorAll( 'form input[name="action"][value="taxmod_node"]' ).forEach( function ( aktion ) {
			var id   = aktion.form ? aktion.form.querySelector( 'input[name="id"]' ) : null;
			var feld = aktion.form ? aktion.form.querySelector( 'input[name="taxmod_inherited"]' ) : null;

			if ( ! id || id.value !== knoten ) {
				return;
			}

			if ( ! feld ) {
				feld = document.createElement( 'input' );
				feld.type = 'hidden';
				feld.name = 'taxmod_inherited';
				aktion.form.appendChild( feld );
			}

			feld.value = '1';
		} );

		try {
			adresse = new URL( window.location.href );
			adresse.searchParams.set( 'taxmod_inherited', '1' );
			window.history.replaceState( window.history.state, '', adresse.toString() );
		} catch ( e ) {
			// Without the address the forms still carry it.
		}
	}

	document.addEventListener( 'click', function ( ereignis ) {
		var knopf = ereignis.target instanceof Element ? ereignis.target.closest( 'a[data-taxmod-inherited]' ) : null;
		var zeile = knopf ? knopf.closest( 'tr' ) : null;

		if ( ! zeile ) {
			return;
		}

		ereignis.preventDefault();
		knopf.setAttribute( 'aria-busy', 'true' );

		fetch( knopf.getAttribute( 'data-taxmod-inherited' ), { credentials: 'same-origin' } )
			.then( function ( antwort ) {
				if ( ! antwort.ok ) {
					throw new Error( 'geerbt' );
				}

				return antwort.text();
			} )
			.then( function ( markup ) {
				var koerper = document.createElement( 'tbody' );

				koerper.innerHTML = markup;

				while ( koerper.firstChild ) {
					zeile.parentNode.insertBefore( koerper.firstChild, zeile );
				}

				zeile.remove();
				gezeigtMerken( new URL( knopf.getAttribute( 'data-taxmod-inherited' ), window.location.href ).searchParams.get( 'id' ) || '' );
			} )
			.catch( function () {
				window.location.href = knopf.href;
			} );
	} );
}() );

/**
 * Das Kästchen des Farb-Renderers folgt der Wahl (D-1080): die Farbwerte stehen am Auswahlfeld.
 */
( function () {
	'use strict';

	document.addEventListener( 'change', function ( ereignis ) {
		var feld = ereignis.target;
		var werte;
		var kaestchen;
		var hex;

		if ( ! feld || ! feld.matches || ! feld.matches( 'select[data-taxmod-swatches]' ) ) {
			return;
		}

		try {
			werte = JSON.parse( feld.getAttribute( 'data-taxmod-swatches' ) || '{}' ) || {};
		} catch ( fehler ) {
			werte = {};
		}

		kaestchen = feld.parentNode ? feld.parentNode.querySelector( '.taxmod-swatch' ) : null;
		hex       = werte[ feld.value ] || '';

		if ( ! kaestchen ) {
			return;
		}

		// 'none', not '': the server's colour stands in the stylesheet as `--taxmod-swatch`, and clearing the inline value would bring it back.
		kaestchen.style.background = /^#[0-9a-fA-F]{6}$/.test( hex ) ? hex : 'none';
		kaestchen.style.border     = /^#[0-9a-fA-F]{6}$/.test( hex ) ? '1px solid #8c8f94' : '1px dashed #8c8f94';
	} );
}() );

/**
 * D-1090: der Satzbaum fest auf der Seite. Ein Klick öffnet den Satz (`data-taxmod-pick`, `__ID__` steht für ihn); mit
 * `data-taxmod-drag` lassen sich Sätze auf Sätze ziehen. Der Modeller meldet nur — `taxmod-record-drop` mit `record`
 * (gezogener Satz oder null), `target` (Ziel) und `item` (was ein Modul selbst mitgab, `application/x-taxmod-item`);
 * was daraus wird, entscheidet das Modul.
 *
 * ⚠️ *Eine Regel gilt immer und deshalb hier: ein Satz landet nicht auf sich selbst und nicht in etwas, das unter ihm liegt.
 * Der Baum ist im Dokument flach, darunter heisst: die folgenden Zeilen, solange sie tiefer stehen.*
 */
( function () {
	'use strict';

	var SATZ  = 'application/x-taxmod-record';
	var DING  = 'application/x-taxmod-item';
	var gezogen = null;

	function idVon( zeile ) {
		var knopf = zeile ? zeile.querySelector( 'input[type="radio"]' ) : null;

		return knopf ? parseInt( knopf.value, 10 ) : null;
	}

	function darunter( zeile ) {
		var tiefe = parseInt( zeile.getAttribute( 'data-depth' ) || '0', 10 );
		var ids   = [];
		var naechste = zeile.nextElementSibling;

		while ( naechste && naechste.classList.contains( 'taxmod-tree-row' ) && parseInt( naechste.getAttribute( 'data-depth' ) || '0', 10 ) > tiefe ) {
			ids.push( idVon( naechste ) );
			naechste = naechste.nextElementSibling;
		}

		return ids;
	}

	function ziel( element ) {
		var frei = element && element.closest ? element.closest( '[data-taxmod-drop-record]' ) : null;
		var zeile;

		if ( frei ) {
			return { element: frei, id: parseInt( frei.getAttribute( 'data-taxmod-drop-record' ) || '0', 10 ) };
		}

		zeile = element && element.closest ? element.closest( '.taxmod-record-tree[data-taxmod-drag] .taxmod-tree-row' ) : null;

		return zeile && idVon( zeile ) !== null ? { element: zeile, id: idVon( zeile ) } : null;
	}

	// D-1095: in einem Baum mit `data-taxmod-drag-order` heisst das obere Viertel einer Zeile «davor», das untere «danach»,
	// die Mitte «hinein». Nur ein gezogener Satz wird eingereiht, nie ein Ding eines Moduls.
	function lage( wohin, ereignis ) {
		var baum = wohin.element.closest ? wohin.element.closest( '.taxmod-record-tree[data-taxmod-drag-order]' ) : null;
		var r, y;

		if ( ! baum || ! gezogen || ! wohin.element.classList.contains( 'taxmod-tree-row' ) ) {
			return 'into';
		}

		r = wohin.element.getBoundingClientRect();
		y = ( ereignis.clientY - r.top ) / ( r.height || 1 );

		return y < 0.25 ? 'before' : ( y > 0.75 ? 'after' : 'into' );
	}

	function markieren( element, wo ) {
		element.classList.toggle( 'taxmod-drop-over', wo === 'into' );
		element.classList.toggle( 'taxmod-drop-before', wo === 'before' );
		element.classList.toggle( 'taxmod-drop-after', wo === 'after' );
	}

	function erlaubt( wohin ) {
		if ( ! gezogen ) {
			return true;
		}

		return wohin.id !== gezogen.id && gezogen.unten.indexOf( wohin.id ) === -1;
	}

	function zeilenVorbereiten() {
		document.querySelectorAll( '.taxmod-record-tree[data-taxmod-drag] .taxmod-tree-row' ).forEach( function ( zeile ) {
			zeileZiehbar( { target: zeile } );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', zeilenVorbereiten );
	} else {
		zeilenVorbereiten();
	}

	// *His report 2026-11-20 20:28: «Wenn ich ohne den anzuwählen vorher den drauf drücke und ziehe, dann passiert nichts, dann
	// selektiert er im Baum.» The press lands on the row's label, which some browsers treat as a click on its radio rather than
	// the start of a drag of the row around it — so the label is draggable itself (its dragstart reaches the row's handler), and
	// a row drawn after the page (a dialog's body, a branch loaded later) gets the same the moment the pointer is over it.*
	function zeileZiehbar( ereignis ) {
		var zeile = ereignis.target && ereignis.target.closest ? ereignis.target.closest( '.taxmod-record-tree[data-taxmod-drag] .taxmod-tree-row' ) : null;
		var schild;

		if ( ! zeile || zeile.hasAttribute( 'data-taxmod-ziehbar' ) || idVon( zeile ) === null ) {
			return;
		}

		zeile.setAttribute( 'data-taxmod-ziehbar', '' );
		zeile.setAttribute( 'draggable', 'true' );
		schild = zeile.querySelector( 'label' );

		if ( schild ) {
			schild.setAttribute( 'draggable', 'true' );
		}
	}

	document.addEventListener( 'mouseover', zeileZiehbar );
	document.addEventListener( 'pointerdown', zeileZiehbar, true );

	// *His report 2026-11-19 05:49: «wenn ich nochmal auf 7 Segment Anzeige klicke … lädt aber nicht» — a click on the row already
	// chosen sends no change, so the click opens it too; and the page opened from the tree starts at its top («scrollt nach unten
	// und bleibt unten»), as after a jump of the modeller's own tree (D-807).*
	function oeffnen( baum, feld ) {
		if ( baum.hasAttribute( 'data-taxmod-going' ) ) {
			return;
		}

		baum.setAttribute( 'data-taxmod-going', '' );

		try {
			window.sessionStorage.setItem( 'taxmod.sprung', '1' );
		} catch ( e ) {
			// Ohne Speicher bleibt die Stelle — die Vorgabe.
		}

		window.location.href = baum.getAttribute( 'data-taxmod-pick' ).split( '__ID__' ).join( encodeURIComponent( feld.value ) );
	}

	document.addEventListener( 'change', function ( ereignis ) {
		var feld  = ereignis.target;
		var baum  = feld && feld.closest ? feld.closest( '.taxmod-record-tree[data-taxmod-pick]' ) : null;

		if ( ! baum || feld.type !== 'radio' ) {
			return;
		}

		oeffnen( baum, feld );
	} );

	document.addEventListener( 'click', function ( ereignis ) {
		var feld = ereignis.target instanceof HTMLInputElement ? ereignis.target : null;
		var baum = feld && feld.type === 'radio' ? feld.closest( '.taxmod-record-tree[data-taxmod-pick]' ) : null;

		// A click on the row already chosen: the browser sends no change.
		if ( baum && feld.defaultChecked ) {
			oeffnen( baum, feld );
		}
	} );

	document.addEventListener( 'dragstart', function ( ereignis ) {
		var zeile = ereignis.target && ereignis.target.closest ? ereignis.target.closest( '.taxmod-record-tree[data-taxmod-drag] .taxmod-tree-row' ) : null;

		gezogen = null;

		if ( ! zeile || idVon( zeile ) === null ) {
			return;
		}

		gezogen = { id: idVon( zeile ), unten: darunter( zeile ) };
		ereignis.dataTransfer.effectAllowed = 'move';
		ereignis.dataTransfer.setData( SATZ, String( gezogen.id ) );
		ereignis.dataTransfer.setData( 'text/plain', String( gezogen.id ) );
	} );

	document.addEventListener( 'dragend', function () {
		gezogen = null;
		document.querySelectorAll( '.taxmod-drop-over, .taxmod-drop-before, .taxmod-drop-after' ).forEach( function ( markiert ) {
			markieren( markiert, '' );
		} );
	} );

	document.addEventListener( 'dragover', function ( ereignis ) {
		var wohin = ziel( ereignis.target );
		var typen = Array.prototype.slice.call( ereignis.dataTransfer ? ereignis.dataTransfer.types : [] );

		if ( ! wohin || ( typen.indexOf( SATZ ) === -1 && typen.indexOf( DING ) === -1 ) || ! erlaubt( wohin ) ) {
			return;
		}

		ereignis.preventDefault();
		ereignis.dataTransfer.dropEffect = 'move';
		markieren( wohin.element, lage( wohin, ereignis ) );
	} );

	document.addEventListener( 'dragleave', function ( ereignis ) {
		var wohin = ziel( ereignis.target );

		if ( wohin && ! wohin.element.contains( ereignis.relatedTarget ) ) {
			markieren( wohin.element, '' );
		}
	} );

	document.addEventListener( 'drop', function ( ereignis ) {
		var wohin = ziel( ereignis.target );
		var satz, wo;

		if ( ! wohin || ! erlaubt( wohin ) ) {
			return;
		}

		ereignis.preventDefault();
		wo = lage( wohin, ereignis );
		markieren( wohin.element, '' );
		satz = ereignis.dataTransfer.getData( SATZ );
		wohin.element.dispatchEvent( new CustomEvent( 'taxmod-record-drop', {
			bubbles: true,
			detail: {
				record: satz === '' ? null : parseInt( satz, 10 ),
				target: wohin.id,
				item: ereignis.dataTransfer.getData( DING ) || null,
				where: wo,
			},
		} ) );
		gezogen = null;
	} );
}() );

/**
 * Der Code-Editor (D-1180): jedes Textfeld mit `data-taxmod-code` wird ein CodeMirror in seiner Sprache.
 *
 * ⚠️ *Der Editor schreibt bei jeder Änderung ins Textfeld zurück — gespeichert wird weiter das Textfeld, auch wenn es über
 * `form="…"` ausserhalb seines Formulars steht. Felder, die später erscheinen (Dialoge, nachgeladene Details), werden beim
 * Erscheinen hergerichtet.*
 */
( function () {
	'use strict';

	var MODI = {
		json: 'application/json',
		xml: 'application/xml',
		css: 'text/css',
		zpl: 'text/plain',
	};

	function herrichten( feld ) {
		var grund = window.taxmodCodeEditor;
		var sprache = feld.getAttribute( 'data-taxmod-code' ) || 'json';
		var einstellungen;
		var editor;

		if ( feld.taxmodCode || ! grund || ! window.wp || ! window.wp.codeEditor ) {
			return;
		}

		feld.taxmodCode = true;
		einstellungen = Object.assign( {}, grund );
		einstellungen.codemirror = Object.assign( {}, grund.codemirror || {}, {
			mode: MODI[ sprache ] || 'text/plain',
			lint: sprache === 'json',
			gutters: sprache === 'json' ? [ 'CodeMirror-lint-markers' ] : [],
			lineNumbers: true,
			readOnly: feld.disabled || feld.readOnly,
		} );

		editor = window.wp.codeEditor.initialize( feld, einstellungen ).codemirror;
		editor.setSize( null, Math.max( 3, parseInt( feld.getAttribute( 'rows' ) || '12', 10 ) ) * 1.5 + 'em' );
		editor.on( 'change', function () {
			editor.save();
			feld.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} );

		// ⚠️ *In einem zugeklappten Abschnitt oder geschlossenen Dialog misst CodeMirror null Breite — beim Sichtbarwerden neu zeichnen.*
		if ( window.IntersectionObserver ) {
			new IntersectionObserver( function ( eintraege ) {
				if ( eintraege.some( function ( e ) { return e.isIntersecting; } ) ) {
					editor.refresh();
				}
			} ).observe( editor.getWrapperElement() );
		}
	}

	function alleIn( wurzel ) {
		var felder;
		var i;

		if ( ! wurzel || ! wurzel.querySelectorAll ) {
			return;
		}

		if ( wurzel.matches && wurzel.matches( 'textarea[data-taxmod-code]' ) ) {
			herrichten( wurzel );
		}

		felder = wurzel.querySelectorAll( 'textarea[data-taxmod-code]' );

		for ( i = 0; i < felder.length; i++ ) {
			herrichten( felder[ i ] );
		}
	}

	function los() {
		alleIn( document );
		new MutationObserver( function ( aenderungen ) {
			aenderungen.forEach( function ( aenderung ) {
				aenderung.addedNodes.forEach( alleIn );
			} );
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', los );
	} else {
		los();
	}
}() );

/**
 * His wish 2026-11-09 «platz für alle wählen»: a bulk dialog's button with `data-taxmod-fill` writes the value chosen in the
 * dialog (the field named in `data-taxmod-fill-from`) into the field `<fill>[…]` of every row whose own checkbox is ticked —
 * a choice of the tree, a select or a plain field — and says how many (D-1203). Nothing is sent; the rows' form saves them.
 */
( function () {
	'use strict';

	function chosen( dialog, from ) {
		var radio = dialog.querySelector( 'input[type=radio][name="' + from + '"]:checked' );
		var field = radio || dialog.querySelector( '[name="' + from + '"]' );

		return field ? field.value : '';
	}

	function put( row, name, value ) {
		var fields = row.querySelectorAll( '[name^="' + name + '["]' );
		var done = false;

		fields.forEach( function ( field ) {
			if ( field.type === 'radio' ) {
				if ( field.value !== value ) {
					return;
				}

				field.checked = true;
				// The chooser shows its choice in its opener (D-1163).
				var chooser = field.closest( '.taxmod-chooser' );
				var word = field.parentNode.textContent.trim();

				if ( chooser && word !== '' ) {
					chooser.querySelectorAll( ':scope > .taxmod-dialog-open, .taxmod-chooser-current' ).forEach( function ( shown ) {
						shown.textContent = word;
					} );
				}
			} else if ( field.type !== 'checkbox' ) {
				field.value = value;
			} else {
				return;
			}

			field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			done = true;
		} );

		return done;
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-taxmod-fill]' ) : null;

		if ( ! button ) {
			return;
		}

		var dialog = button.closest( '.taxmod-dialog' ) || button.parentNode;
		var value = chosen( dialog, button.dataset.taxmodFillFrom );
		var count = 0;
		var waiting = 0;
		var told = false;

		function tell() {
			if ( waiting > 0 || told ) {
				return;
			}

			told = true;

			var text = count === 0 ? button.dataset.taxmodFillNone : button.dataset.taxmodFillDone.replace( '%d', String( count ) );

			if ( window.taxmodMessage ) {
				window.taxmodMessage( text, count === 0 ? 'bad' : 'ok' );
			} else {
				window.alert( text );
			}
		}

		document.querySelectorAll( 'tr' ).forEach( function ( row ) {
			var tick = row.querySelector( ':scope > .check-column input[type=checkbox]' );

			if ( ! tick || ! tick.checked || tick.disabled || value === '' ) {
				return;
			}

			// A row's chooser that shares its tree with the page (D-866) holds only a placeholder until it is opened: the tree is
			// put in first, fetched where it is large (D-898), and the value is written once it stands there.
			var stub = row.querySelector( '.taxmod-record-stub[data-taxmod-name^="' + button.dataset.taxmodFill + '["]' );
			var held = false;

			if ( stub && window.taxmodPutBodies ) {
				var holder = stub.parentNode;

				window.taxmodPutBodies( holder, function () {
					if ( held ) {
						waiting--;
						count += put( row, button.dataset.taxmodFill, value ) ? 1 : 0;
						tell();
					}
				} );

				if ( holder.querySelector( '.taxmod-record-stub' ) && document.querySelector( 'template.taxmod-shared-body[data-taxmod-body="' + stub.getAttribute( 'data-taxmod-body' ) + '"][data-taxmod-src]' ) ) {
					held = true;
					waiting++;

					return;
				}
			}

			count += put( row, button.dataset.taxmodFill, value ) ? 1 : 0;
		} );

		tell();
	} );
}() );

/**
 * D-1550: a field choice («Feld» of a rule filter) offers the fields of the node chosen in another field of the same form. When that
 * node is chosen anew, the choice asks the server for the new node's fields and refills — no save in between. His word 21.11.2026:
 * «wenn ich jetzt am Knoten ausgewählt habe, dann müsste ja eigentlich ein Event geschickt werden … für was wir dann Events haben».
 *
 * ```mermaid
 * flowchart LR
 *   K["taxmod:chosen …[knoten] or the row's …[art]"] --> F["fetch taxmod_node_fields (node, kind)"] --> S["refill select[data-taxmod-fields-of=knoten]"]
 * ```
 */
( function () {
	'use strict';

	var cache = {};

	// A form field named «id» shadows form.id, so the attribute is read.
	function idOf( form ) {
		return form && form.getAttribute ? form.getAttribute( 'id' ) || '' : '';
	}

	function formOf( element ) {
		return element.getAttribute( 'form' ) || idOf( element.form );
	}

	function relationOf( name ) {
		var match = /\[(\d+)\]$/.exec( name || '' );

		return match ? match[ 1 ] : '';
	}

	function chosenNode( relation, form ) {
		var picked = null;

		document.querySelectorAll( 'input[name$="[' + relation + ']"], select[name$="[' + relation + ']"]' ).forEach( function ( field ) {
			if ( formOf( field ) !== form || ( field.type === 'radio' && ! field.checked ) || field.value === '' ) {
				return;
			}
			picked = field.value;
		} );

		return picked;
	}

	function fill( select, fields ) {
		var now = select.value;

		while ( select.options.length > 0 && select.options[ select.options.length - 1 ].value !== '' ) {
			select.remove( select.options.length - 1 );
		}

		if ( select.options.length === 0 ) {
			select.add( new Option( '', '' ) );
		}

		fields.forEach( function ( field ) {
			select.add( new Option( field.name, field.id, false, field.id === now ) );
		} );
		select.disabled = fields.length === 0;
		select.classList.toggle( 'taxmod-unsatisfiable', fields.length === 0 );
	}

	// D-1552: the kind chosen in the select's own row — the same name with the kind's relation as its last part.
	function kindOf( select ) {
		var kindField = select.getAttribute( 'data-taxmod-kind-field' );

		if ( ! kindField ) {
			return '';
		}

		var name   = select.name.replace( /\[\d+\]$/, '[' + kindField + ']' );
		var picked = '';

		document.querySelectorAll( '[name="' + name.replace( /"/g, '\\"' ) + '"]' ).forEach( function ( field ) {
			if ( ( field.type === 'radio' && ! field.checked ) || field.value === '' ) {
				return;
			}
			picked = field.value;
		} );

		return picked;
	}

	function refillOne( select ) {
		var relation = select.getAttribute( 'data-taxmod-fields-of' );
		var node     = chosenNode( relation, formOf( select ) );
		var kind     = kindOf( select );

		if ( ! node && ! kind ) {
			fill( select, [] );

			return;
		}

		var url = new URL( select.getAttribute( 'data-taxmod-fields-url' ), window.location.href );

		url.searchParams.set( 'node', node || '' );

		if ( kind ) {
			url.searchParams.set( 'kind', kind );
			url.searchParams.set( 'key', select.getAttribute( 'data-taxmod-kind-key' ) || '' );
			url.searchParams.set( 'from', select.getAttribute( 'data-taxmod-kind-from' ) || '' );
		}

		var key = url.toString();
		var got = cache[ key ] || window.fetch( key, { credentials: 'same-origin' } ).then( function ( answer ) {
			return answer.ok ? answer.json() : Promise.reject( answer.status );
		} ).then( function ( answer ) {
			return answer && answer.success ? answer.data : [];
		} );

		cache[ key ] = got;
		got.then( function ( fields ) {
			fill( select, fields );
			refillValue( select );
		} ).catch( function () {
			delete cache[ key ];
		} );
	}

	// D-1551: the node's choice is the event — in its dialog only once «OK» keeps it. D-1552: so is a row's kind.
	document.addEventListener( 'taxmod:chosen', function ( event ) {
		var detail   = event.detail || {};
		var relation = relationOf( detail.field );
		var form     = idOf( detail.form );

		if ( ! relation ) {
			return;
		}

		document.querySelectorAll( 'select[data-taxmod-fields-of="' + relation + '"]' ).forEach( function ( select ) {
			if ( formOf( select ) === form ) {
				refillOne( select );
			}
		} );

		document.querySelectorAll( 'select[data-taxmod-kind-field="' + relation + '"]' ).forEach( function ( select ) {
			if ( select.name.replace( /\[\d+\]$/, '' ) === String( detail.field ).replace( /\[\d+\]$/, '' ) ) {
				refillOne( select );
			}
		} );
	} );

	// D-1552: the row's value follows the field chosen in the row — a choice of that field's values, or one line.
	function rowOf( name ) {
		return String( name || '' ).replace( /\[\d+\]$/, '' );
	}

	function valueControls( feldSelect ) {
		var relation = relationOf( feldSelect.name );
		var row      = rowOf( feldSelect.name );

		return Array.prototype.filter.call( document.querySelectorAll( 'select[data-taxmod-value-of="' + relation + '"], input[id^="taxmod-value-of-' + relation + '-"]' ), function ( control ) {
			return rowOf( control.name ) === row;
		} );
	}

	function swapValue( control, values, feldRelation ) {
		var replacement;

		if ( values.length > 0 ) {
			replacement = document.createElement( 'select' );
			replacement.className = 'taxmod-choice';
			replacement.setAttribute( 'data-taxmod-value-of', feldRelation );
			replacement.add( new Option( '', '' ) );
			values.forEach( function ( value ) {
				replacement.add( new Option( value.name, value.id, false, value.id === control.value ) );
			} );
		} else {
			replacement = document.createElement( 'input' );
			replacement.type = 'text';
			replacement.id = 'taxmod-value-of-' + feldRelation + '-' + Math.random().toString( 36 ).slice( 2, 12 );
			replacement.value = control.tagName === 'SELECT' ? '' : control.value;
		}

		replacement.name = control.name;

		if ( control.getAttribute( 'form' ) ) {
			replacement.setAttribute( 'form', control.getAttribute( 'form' ) );
		}

		control.replaceWith( replacement );
	}

	function refillValue( feldSelect ) {
		var controls = valueControls( feldSelect );

		if ( controls.length === 0 ) {
			return;
		}

		var url = new URL( feldSelect.getAttribute( 'data-taxmod-fields-url' ), window.location.href );

		url.searchParams.set( 'action', 'taxmod_field_values' );
		url.searchParams.set( 'field', feldSelect.value || '0' );

		var key = url.toString();
		var got = cache[ key ] || window.fetch( key, { credentials: 'same-origin' } ).then( function ( answer ) {
			return answer.ok ? answer.json() : Promise.reject( answer.status );
		} ).then( function ( answer ) {
			return answer && answer.success ? answer.data : [];
		} );

		cache[ key ] = got;
		got.then( function ( values ) {
			controls.forEach( function ( control ) {
				swapValue( control, values, relationOf( feldSelect.name ) );
			} );
		} ).catch( function () {
			delete cache[ key ];
		} );
	}

	document.addEventListener( 'taxmod:chosen', function ( event ) {
		var detail = event.detail || {};

		document.querySelectorAll( 'select[data-taxmod-fields-of]' ).forEach( function ( select ) {
			if ( select.name === detail.field ) {
				refillValue( select );
			}
		} );
	} );

	// A filter row added after the node was chosen starts from the template, empty (and so disabled): it fills itself when it arrives.
	new MutationObserver( function ( changes ) {
		changes.forEach( function ( change ) {
			change.addedNodes.forEach( function ( added ) {
				if ( ! ( added instanceof Element ) ) {
					return;
				}

				var found = added.matches( 'select[data-taxmod-fields-of]' ) ? [ added ] : Array.prototype.slice.call( added.querySelectorAll( 'select[data-taxmod-fields-of]' ) );

				found.forEach( function ( select ) {
					if ( select.options.length <= 1 ) {
						refillOne( select );
					}
				} );
			} );
		} );
	} ).observe( document.documentElement, { childList: true, subtree: true } );
}() );

/**
 * «Zurück» in a dialog whose action is risky (ListPage::DIALOG_BACK) closes it the way «Abbrechen» does: through the dialog's ✕,
 * so what the dialog had changed is put back by the one place that does it (D-804).
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var back = event.target && event.target.closest ? event.target.closest( '.taxmod-dialog-back' ) : null;
		var panel = back ? back.closest( '.taxmod-dialog-panel' ) : null;
		var close = panel ? panel.querySelector( '.taxmod-dialog-close.taxmod-dialog-cancel' ) : null;

		if ( close ) {
			event.preventDefault();
			close.click();
		}
	} );
}() );

/**
 * D-1571: «+ Festlegung» of a compact form — the chosen optional field comes into view, ✕ empties it and puts it back into the
 * choice. Nothing is saved here: «Speichern» writes what the form holds, and an emptied field is stored as empty.
 */
( function () {
	'use strict';

	function formOf( element ) {
		return element.closest( '.taxmod-form' );
	}

	function choiceOf( form ) {
		return form ? form.querySelector( '.taxmod-form-adding .taxmod-field-choice' ) : null;
	}

	function hideShown() {
		document.querySelectorAll( '.taxmod-form-adding .taxmod-field-choice' ).forEach( function ( choice ) {
			var form = formOf( choice );
			choice.querySelectorAll( 'option' ).forEach( function ( option ) {
				var row = option.value === '' ? null : form.querySelector( '[data-taxmod-optional="' + option.value + '"]' );
				option.hidden = !! row && ! row.hidden;
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', hideShown );
	} else {
		hideShown();
	}

	document.addEventListener( 'click', function ( event ) {
		var add    = event.target.closest( '.taxmod-field-add' );
		var remove = event.target.closest( '.taxmod-field-remove' );
		var form, choice, row, option;

		if ( add ) {
			form   = formOf( add );
			choice = choiceOf( form );
			row    = choice && choice.value !== '' ? form.querySelector( '[data-taxmod-optional="' + choice.value + '"]' ) : null;
			if ( ! row ) {
				return;
			}
			row.hidden = false;
			option     = choice.querySelector( 'option[value="' + choice.value + '"]' );
			if ( option ) {
				option.hidden = true;
			}
			choice.value = '';
			( row.querySelector( 'input:not([type="hidden"]), select, textarea, button' ) || row ).focus();
			return;
		}

		if ( remove ) {
			row  = remove.closest( '[data-taxmod-optional]' );
			form = formOf( remove );
			if ( ! row ) {
				return;
			}
			// A choice resets itself through its own trash, hidden in a compact form (live check 15).
			row.querySelectorAll( '.taxmod-record-clear' ).forEach( function ( own ) {
				own.click();
			} );
			row.querySelectorAll( 'input, select, textarea' ).forEach( function ( field ) {
				if ( field.type === 'checkbox' || field.type === 'radio' ) {
					field.checked = false;
				} else if ( field.tagName === 'SELECT' ) {
					field.value = '';
				} else if ( field.type !== 'button' && field.type !== 'submit' ) {
					field.value = '';
				}
				field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
			row.hidden = true;
			choice     = choiceOf( form );
			option     = choice ? choice.querySelector( 'option[value="' + row.getAttribute( 'data-taxmod-optional' ) + '"]' ) : null;
			if ( option ) {
				option.hidden = false;
			} else if ( choice ) {
				option             = document.createElement( 'option' );
				option.value       = row.getAttribute( 'data-taxmod-optional' );
				option.textContent = ( row.querySelector( '.taxmod-form-label' ) || {} ).textContent || option.value;
				choice.appendChild( option );
			}
		}
	} );
}() );

// Farbpaar: der Wähler ohne Namen schreibt ins Textfeld daneben, das Textfeld trägt den Wert (EdgeDrawer InputKind::Colour).
( function () {
	document.addEventListener( 'input', function ( event ) {
		var feld = event.target;
		var paar = feld && feld.closest ? feld.closest( '.taxmod-colour-pair' ) : null;

		if ( ! paar ) {
			return;
		}

		var waehler = paar.querySelector( 'input[data-taxmod-colour]' );
		var text    = paar.querySelector( 'input[type="text"]' );

		if ( feld === waehler && text ) {
			text.value = waehler.value;
			text.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} else if ( feld === text && waehler && /^#[0-9a-fA-F]{6}$/.test( text.value ) ) {
			waehler.value = text.value;
		}
	} );
}() );

/* D-1684: «Ansehen» beside a reference field appears once something is chosen and points at it. */
( function () {
	function refresh( view ) {
		var box = view.closest( '.taxmod-ref' );
		var name = view.getAttribute( 'data-taxmod-ref-input' );
		// A record picker holds its choice in radio buttons: the checked one counts, not the first.
		var input = box ? ( box.querySelector( '[name="' + name + '"]:checked' ) || box.querySelector( '[name="' + name + '"]:not([type="radio"])' ) ) : null;
		var id = input ? parseInt( input.value, 10 ) : 0;

		if ( id > 0 ) {
			view.href = view.getAttribute( 'data-taxmod-ref-view' ).replace( '%d', String( id ) );
			view.hidden = false;
		} else {
			view.hidden = true;
		}

		linked( box, id > 0 ? view : null );
	}

	// Stefan 30.12. «Das Auge muss man da machen? Oben ist ein Link, dann hinterlegt einfach hinter dem Text» and «wenn ich hier
	// abspringe … macht er eine neue Tab auf»: the chosen word is the link itself, into a new tab, so the unsaved form stays; the eye
	// beside it goes (CSS, taxmod-ref-linked), it did the same.
	function linked( box, view ) {
		var word = box ? box.querySelector( '.taxmod-record-word' ) : null;
		if ( ! box ) {
			return;
		}
		box.classList.toggle( 'taxmod-ref-linked', !! ( word && view ) );
		if ( word && view ) {
			word.setAttribute( 'role', 'link' );
			word.setAttribute( 'tabindex', '0' );
			word.title = view.getAttribute( 'title' ) || '';
		} else if ( word ) {
			word.removeAttribute( 'role' );
			word.removeAttribute( 'tabindex' );
		}
	}

	function follow( event ) {
		var word = event.target instanceof Element ? event.target.closest( '.taxmod-ref-linked .taxmod-record-word' ) : null;
		var view = word ? word.closest( '.taxmod-ref' ).querySelector( '[data-taxmod-ref-view]' ) : null;
		if ( ! view || view.hidden || ( event.type === 'keydown' && event.key !== 'Enter' ) ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		window.open( view.href, '_blank', 'noopener' );
	}

	document.addEventListener( 'click', follow, true );
	document.addEventListener( 'keydown', follow, true );

	// A field drawn without its own «view» takes a copy of the page's one for its chooser (ListPage::referenceView).
	function adopt( box ) {
		// A field that draws its own «view» keeps it; the page's one is for fields without.
		if ( box.querySelector( '[data-taxmod-ref-view], .taxmod-reference-view' ) ) {
			return;
		}
		var named = box.querySelector( '[name]' );
		var name = named ? named.getAttribute( 'name' ) : '';
		var proto = null;
		document.querySelectorAll( 'template[data-taxmod-ref-proto]' ).forEach( function ( t ) {
			var prefix = t.getAttribute( 'data-taxmod-ref-proto' );
			if ( ! proto && prefix !== '' && name.indexOf( prefix ) === 0 ) {
				proto = t;
			}
		} );
		if ( ! proto ) {
			return;
		}
		var view = proto.content.firstElementChild.cloneNode( true );
		view.setAttribute( 'data-taxmod-ref-input', name );
		view.hidden = true;
		box.appendChild( view );
	}

	function all() {
		document.querySelectorAll( '.taxmod-ref' ).forEach( adopt );
		document.querySelectorAll( '[data-taxmod-ref-view]' ).forEach( function ( view ) {
			if ( view.closest( '.taxmod-ref' ) ) {
				refresh( view );
			}
		} );
	}

	document.addEventListener( 'change', function ( event ) {
		var box = event.target.closest && event.target.closest( '.taxmod-ref' );
		if ( box ) {
			adopt( box );
			box.querySelectorAll( '[data-taxmod-ref-view]' ).forEach( refresh );
		}
	} );
	// A chooser that sets its hidden input by script announces it with an input event or not at all: look again after each click.
	document.addEventListener( 'click', function () {
		window.setTimeout( all, 0 );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', all );
	} else {
		all();
	}
}() );

/**
 * A big record form sends only the fields that changed (Earth 11.12.: an order form with 5011 inputs, the live server takes 4000 and
 * dropped the rest without a word). The save touches only what it is sent, so an unchanged field left out stays as it is.
 *
 * ⚠️ A field is judged as a whole: a list (`[values]`) goes complete or not at all, and a field that lost or gained an input counts
 * as changed. What a script added after loading is always sent. Small forms are untouched.
 */
( function () {
	'use strict';

	var PREFIX = 'taxmod_value[';
	var FROM   = 900;
	var start  = new WeakMap();
	var counts = new WeakMap();

	function group( name ) {
		var at = name.indexOf( '[values]' );
		return at === -1 ? name : name.slice( 0, at );
	}

	function state( el ) {
		if ( el.type === 'checkbox' || el.type === 'radio' ) {
			return el.checked ? '1' : '0';
		}
		if ( el.tagName === 'SELECT' ) {
			return Array.prototype.map.call( el.options, function ( o ) {
				return o.selected ? '1' : '0';
			} ).join( '' );
		}
		return el.value;
	}

	function fields( form ) {
		return Array.prototype.filter.call( form.elements, function ( el ) {
			return el.name && el.name.indexOf( PREFIX ) === 0;
		} );
	}

	function tally( list ) {
		var out = {};
		list.forEach( function ( el ) {
			var g = group( el.name );
			out[ g ] = ( out[ g ] || 0 ) + 1;
		} );
		return out;
	}

	function remember() {
		document.querySelectorAll( 'form' ).forEach( function ( form ) {
			var list = fields( form );
			list.forEach( function ( el ) {
				start.set( el, state( el ) );
			} );
			counts.set( form, tally( list ) );
		} );
	}

	document.addEventListener( 'formdata', function ( event ) {
		var form = event.target;
		var data = event.formData;
		var before = counts.get( form );
		var list, now, changed = {}, names = {};

		if ( ! before ) {
			return;
		}
		list = fields( form );
		if ( list.length === 0 ) {
			return;
		}
		now = tally( list );
		list.forEach( function ( el ) {
			var g = group( el.name );
			names[ el.name ] = g;
			if ( ! start.has( el ) || start.get( el ) !== state( el ) || now[ g ] !== before[ g ] ) {
				changed[ g ] = true;
			}
		} );
		Object.keys( before ).forEach( function ( g ) {
			if ( ! now[ g ] ) {
				changed[ g ] = true;
			}
		} );
		// Stefan 12.12. (Material 46990): «Meine Eingabe trotzdem speichern» schrieb die ganze alte Maske und löschte so die Verdrahtung,
		// die ein anderer inzwischen gesetzt hatte. Jedes Formular sagt darum mit, welche Felder es geändert hat; nur diese schreibt
		// «trotzdem speichern» (D-1148). Das normale Speichern liest die Liste nicht.
		Object.keys( changed ).forEach( function ( g ) {
			data.append( 'taxmod_changed[]', g );
		} );
		if ( list.length < FROM ) {
			return;
		}
		Object.keys( names ).forEach( function ( name ) {
			if ( ! changed[ names[ name ] ] ) {
				data.delete( name );
			}
		} );
	}, true );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', remember );
	} else {
		remember();
	}
}() );

/**
 * Platz für Schwebendes im Rollrahmen (D-1754, zweiter Nachtrag 12.12., Earth-e2e Fotos 81/83).
 *
 * Der Rollrahmen einer Liste (`.taxmod-table-scroll`) rollt waagerecht und schneidet darum auch nach unten: die Trefferliste
 * einer Satzauswahl und der Satz eines Hinweises in den letzten Zeilen wären nur hinter einem eigenen Rollbalken zu sehen.
 * 0.2.385 liess den Rahmen nichts schneiden, solange etwas offen stand — dann ragte aber die ganze Tabelle über ihre Karte,
 * und die Liste hing unter dem Hauptbereich der Seite. Darum bleibt der Rahmen jetzt ein Rahmen und bekommt unten genau so
 * viel Platz (`--taxmod-float-room`, screen.css), wie das Schwebende über ihn hinausragt; die offene Trefferliste wird in
 * Sicht gerollt. Im Dialog steht die Liste im Fluss (admin.css) und braucht nichts davon.
 */
( function () {
	'use strict';

	var RAUM    = '--taxmod-float-room';
	var RAHMEN  = '.taxmod-table-scroll';
	var LISTE   = '.taxmod-record-hits';
	var HINWEIS = '.taxmod-hint';
	var LUFT    = 8; // der Schatten der Liste und ein Rand darunter

	function schwebendes( rahmen ) {
		var teile = Array.prototype.slice.call( rahmen.querySelectorAll( LISTE + ':not([hidden])' ) );

		Array.prototype.forEach.call( rahmen.querySelectorAll( HINWEIS + ':hover, ' + HINWEIS + ':focus, ' + HINWEIS + ':focus-within' ), function ( hinweis ) {
			var satz = hinweis.querySelector( '.taxmod-hint-text' );

			if ( satz ) {
				teile.push( satz );
			}
		} );

		return teile;
	}

	/** Wie weit das Schwebende unter den Inhalt des Rahmens reicht — gemessen ohne den Platz, den er schon bekommen hat. */
	function ueberhang( rahmen ) {
		var schon  = parseFloat( rahmen.style.getPropertyValue( RAUM ) ) || 0;
		var balken = rahmen.offsetHeight - rahmen.clientHeight;
		var unten  = rahmen.getBoundingClientRect().bottom - balken - schon;
		var mehr   = 0;

		schwebendes( rahmen ).forEach( function ( teil ) {
			mehr = Math.max( mehr, teil.getBoundingClientRect().bottom - unten );
		} );

		return mehr > 0 ? Math.ceil( mehr ) + LUFT : 0;
	}

	function raumGeben( rahmen ) {
		var runde;
		var mehr;

		// Zweimal: der erste Platz nimmt dem Rahmen seinen senkrechten Balken, und damit kann der waagerechte kommen oder gehen.
		for ( runde = 0; runde < 2; runde++ ) {
			mehr = ueberhang( rahmen );

			if ( mehr > 0 ) {
				rahmen.style.setProperty( RAUM, mehr + 'px' );
			} else {
				rahmen.style.removeProperty( RAUM );
			}
		}

		rahmen.scrollTop = 0;
	}

	function rahmenVon( knoten ) {
		return knoten && knoten.nodeType === 1 && knoten.closest ? knoten.closest( RAHMEN ) : null;
	}

	function listeVon( knoten ) {
		return knoten && knoten.nodeType === 1 && knoten.closest ? knoten.closest( LISTE ) : null;
	}

	if ( ! window.MutationObserver || ! document.body ) {
		return;
	}

	// Trefferlisten: geöffnet, geschlossen oder mit anderen Treffern gefüllt.
	new MutationObserver( function ( aenderungen ) {
		var rahmen = [];
		var offen  = [];

		aenderungen.forEach( function ( aenderung ) {
			var liste = listeVon( aenderung.target );
			var um    = liste ? rahmenVon( liste ) : null;

			if ( ! um ) {
				return;
			}

			if ( rahmen.indexOf( um ) < 0 ) {
				rahmen.push( um );
			}

			if ( ! liste.hidden && offen.indexOf( liste ) < 0 ) {
				offen.push( liste );
			}
		} );

		rahmen.forEach( raumGeben );
		// «nearest» rollt nur, wenn die Liste nicht schon ganz zu sehen ist — auch den Hauptbereich der Seite.
		offen.forEach( function ( liste ) {
			if ( liste.scrollIntoView ) {
				liste.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
			}
		} );
	} ).observe( document.body, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'hidden' ] } );

	// Hinweise zeigt das Stylesheet allein (D-661); gemessen wird, wenn der Zeiger oder der Fokus sie erreicht oder verlässt.
	[ 'mouseover', 'mouseout', 'focusin', 'focusout' ].forEach( function ( art ) {
		document.addEventListener( art, function ( ereignis ) {
			var ziel   = ereignis.target && ereignis.target.nodeType === 1 && ereignis.target.closest ? ereignis.target.closest( HINWEIS ) : null;
			var rahmen = ziel ? rahmenVon( ziel ) : null;

			if ( rahmen ) {
				window.setTimeout( function () {
					raumGeben( rahmen );
				}, 0 );
			}
		} );
	} );

	window.addEventListener( 'resize', function () {
		Array.prototype.forEach.call( document.querySelectorAll( RAHMEN ), function ( rahmen ) {
			if ( rahmen.style.getPropertyValue( RAUM ) || rahmen.querySelector( LISTE + ':not([hidden])' ) ) {
				raumGeben( rahmen );
			}
		} );
	} );
}() );

/**
 * F50 (Stefan 19.12. «Unterort anlegen und so weiter als Button hinter jedem Knoten»): the module's acts behind every row of an
 * inline record tree — the server draws them once (`template.taxmod-row-actions`), here each row gets a copy with its record for
 * `__ID__`. A link with `taxmod_dialog=<switch id>` opens that dialog of the page it leads to.
 */
( function () {
	'use strict';

	function zeilenAkte( bereich ) {
		( bereich || document ).querySelectorAll( '.taxmod-record-tree > template.taxmod-row-actions' ).forEach( function ( vorlage ) {
			vorlage.parentNode.querySelectorAll( '.taxmod-tree-row' ).forEach( function ( zeile ) {
				var feld = zeile.querySelector( 'input[type="radio"]' );

				if ( ! feld || zeile.querySelector( ':scope > .taxmod-tree-actions' ) ) {
					return;
				}

				var akte = document.createElement( 'span' );

				akte.className = 'taxmod-tree-actions';
				akte.appendChild( vorlage.content.cloneNode( true ) );
				akte.querySelectorAll( 'a[href]' ).forEach( function ( link ) {
					link.setAttribute( 'href', link.getAttribute( 'href' ).split( '__ID__' ).join( encodeURIComponent( feld.value ) ) );
					link.setAttribute( 'draggable', 'false' );
				} );
				zeile.appendChild( akte );
			} );
		} );
	}

	function dialogAusAdresse() {
		var adresse = new URL( window.location.href );
		var name    = adresse.searchParams.get( 'taxmod_dialog' );
		var schalter = name ? document.getElementById( name ) : null;

		if ( ! name ) {
			return;
		}

		// *Einmal: ein Neuladen öffnet ihn nicht wieder.*
		adresse.searchParams.delete( 'taxmod_dialog' );
		window.history.replaceState( window.history.state, '', adresse.toString() );

		if ( schalter instanceof HTMLInputElement && schalter.classList.contains( 'taxmod-dialog-switch' ) && ! schalter.checked ) {
			schalter.checked = true;
			schalter.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	function start() {
		zeilenAkte( document );
		dialogAusAdresse();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}

	document.addEventListener( 'taxmod:replaced', function ( ereignis ) {
		zeilenAkte( ereignis.target instanceof Element ? ereignis.target : document );
	} );
} )();

/*
 * F55 (Stefan 19.12. «bei Stück gibt's eigentlich kein Präfix»): the prefix choice of a unit value follows its unit — hidden while the
 * unit takes none, narrowed to the prefixes it allows otherwise, at once and without a reload. The unit select carries the map.
 */
( function () {
	'use strict';

	function praefixWahl( einheit ) {
		var feld = einheit.getAttribute( 'data-taxmod-prefix-field' );
		var name = einheit.name.replace( /\[\d+\]$/, '[' + feld + ']' );
		var ort  = einheit.parentElement;

		while ( ort ) {
			var treffer = Array.prototype.filter.call( ort.querySelectorAll( 'select' ), function ( s ) {
				return s.name === name;
			} );

			if ( treffer.length ) {
				return treffer[ 0 ];
			}

			ort = ort.parentElement;
		}

		return null;
	}

	function folgen( einheit ) {
		var praefix = praefixWahl( einheit );
		var huelle  = praefix ? praefix.closest( '.taxmod-unit-prefix' ) : null;
		var karte;

		if ( ! huelle ) {
			return;
		}

		try {
			karte = JSON.parse( einheit.getAttribute( 'data-taxmod-unit-prefixes' ) || '{}' );
		} catch ( e ) {
			return;
		}

		var erlaubt = Object.prototype.hasOwnProperty.call( karte, einheit.value ) ? karte[ einheit.value ].map( String ) : null;
		var aus     = erlaubt !== null && erlaubt.length === 0;

		huelle.hidden = aus;

		Array.prototype.forEach.call( praefix.options, function ( o ) {
			var weg = o.value !== '' && ( aus || ( erlaubt !== null && erlaubt.indexOf( o.value ) === -1 ) );
			o.hidden   = weg;
			o.disabled = weg;
		} );

		if ( praefix.selectedOptions.length && praefix.selectedOptions[ 0 ].disabled ) {
			praefix.value = '';
		}
	}

	function alle( wurzel ) {
		Array.prototype.forEach.call( wurzel.querySelectorAll( 'select[data-taxmod-unit-prefixes]' ), folgen );
	}

	document.addEventListener( 'change', function ( ereignis ) {
		var ziel = ereignis.target;

		if ( ziel instanceof HTMLSelectElement && ziel.hasAttribute( 'data-taxmod-unit-prefixes' ) ) {
			folgen( ziel );
		}
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			alle( document );
		} );
	} else {
		alle( document );
	}

	document.addEventListener( 'taxmod:replaced', function ( ereignis ) {
		alle( ereignis.target instanceof Element ? ereignis.target : document );
	} );
} )();

/**
 * Design-Nachtcheck 21.12.: a submit button that needs a field filled (`data-taxmod-needs="<field name>"`,
 * {@see ListPage::dialogAction()} `$needs`) stays off until a field of that name holds a value — a ticked radio or checkbox,
 * else a value other than empty or «0». One place for every module, instead of each page's own script.
 */
( function () {
	'use strict';

	function filled( name ) {
		return [].slice.call( document.querySelectorAll( '[name="' + CSS.escape( name ) + '"]' ) ).some( function ( feld ) {
			if ( feld.type === 'radio' || feld.type === 'checkbox' ) {
				return feld.checked && feld.value !== '';
			}

			return feld.value !== '' && feld.value !== '0';
		} );
	}

	function pruefen() {
		document.querySelectorAll( 'button[data-taxmod-needs]' ).forEach( function ( knopf ) {
			knopf.disabled = ! filled( knopf.getAttribute( 'data-taxmod-needs' ) );
		} );
	}

	[ 'change', 'input', 'taxmod-record-picked', 'taxmod:chosen', 'taxmod:replaced' ].forEach( function ( art ) {
		document.addEventListener( art, pruefen );
	} );
	document.addEventListener( 'click', function () {
		setTimeout( pruefen, 0 );
	} );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', pruefen );
	} else {
		pruefen();
	}
} )();
