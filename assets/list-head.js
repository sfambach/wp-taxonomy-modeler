/**
 * The one table head of every Taxmod list (D-1227, D-1462): every column head sorts, «Group by» stands in the menu «Columns»,
 * and the search and the filter row narrow the list. The bar itself is the server's — bulk actions, filters, «Filter row»,
 * «Columns» in one row, the search on the right (D-1462 replaces the part of D-1240 in which this script rebuilt it).
 *
 * One field, one meaning: where the server marked its answer complete (`data-taxmod-complete`, every hit on this page) and a
 * new question only narrows it, the drawn rows are narrowed and sorted here, at once; otherwise the server is asked, after a
 * short pause, without loading the page (`window.taxmodShow`, D-1408). Either way the address holds the question.
 *
 * ```mermaid
 * flowchart LR
 *   T[typing · Enter · Filter] --> N{complete and narrows?}
 *   N -- yes --> D[narrow the drawn rows] --> A[replaceState]
 *   N -- no --> S[ask the server] --> P[page put in place] --> H[head again]
 * ```
 *
 * A row's details (`tr.taxmod-list-details`) and the rows a module marks `tr.taxmod-list-more` move with the row above
 * them. A cell sorts by its `[data-taxmod-sort]` value when it holds one, else by its text; a row's `data-taxmod-text` is what
 * the server searched in it, its cells split by U+001F.
 *
 * Loaded by `ListPage::table()`, so a module page needs nothing else (D-1187).
 */
( function () {
	'use strict';

	var words = window.taxmodListHeadWords || {};
	var word = function ( key, fallback ) {
		return words[ key ] || fallback;
	};

	function element( tag, className, text ) {
		var node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( text !== undefined ) {
			node.textContent = text;
		}

		return node;
	}

	/**
	 * Stefan 23.12. («stellt es einmal ein und dann bleibt es so»): a list's head — hidden columns, sort, grouping — is kept per user
	 * on the server (`ListPage::saveListHead()`), so it is the same on every device; this browser's copy only bridges until the page
	 * comes again.
	 */
	function load( key ) {
		var kept = ( window.taxmodListHeadWords || {} ).heads || {};

		if ( kept[ key ] && typeof kept[ key ] === 'object' ) {
			return kept[ key ];
		}

		try {
			return JSON.parse( window.localStorage.getItem( key ) || '{}' ) || {};
		} catch ( e ) {
			return {};
		}
	}

	var sending = {};

	function save( key, state ) {
		var words = window.taxmodListHeadWords || {};

		try {
			window.localStorage.setItem( key, JSON.stringify( state ) );
		} catch ( e ) {}

		if ( ! words.ajax || ! words.nonce ) {
			return;
		}

		( words.heads = words.heads || {} )[ key ] = state;
		window.clearTimeout( sending[ key ] );
		sending[ key ] = window.setTimeout( function () {
			var body = new URLSearchParams();

			body.set( 'action', 'taxmod_list_head' );
			body.set( '_ajax_nonce', words.nonce );
			body.set( 'key', key );
			body.set( 'state', JSON.stringify( state ) );
			window.fetch( words.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).catch( function () {} );
		}, 400 );
	}

	/**
	 * D-1378: the one spelling a search compares, as `Wildcard::canonical()` — «µ» is «u», «Ω» is «ohm», no space between a number
	 * and its unit (at most four letters, or a sign), a decimal comma is a point. Change both or neither.
	 */
	function canonical( text ) {
		return text
			.toLocaleLowerCase()
			.replace( /(\d)[\s\u00A0\u2009\u202F]*[x\u00D7][\s\u00A0\u2009\u202F]*(?=\d)/g, '$1x' )
			.replace( /[\u00B5\u03BC]/g, 'u' )
			.replace( /[\u2126\u03A9\u03C9]/g, 'ohm' )
			.replace( /(\d)[\s\u00A0\u2009\u202F]+(?=\p{L}{1,4}(?!\p{L})|[^\p{L}\d\s\u00A0\u2009\u202F])/gu, '$1' )
			.replace( /(\d),(?=\d)/g, '$1.' );
	}

	/** N26: the families `src/Core/Listing/LogicPart.php` knows; change both or neither. */
	var FAMILIES = [ '', 'l', 'h', 's', 'ls', 'as', 'als', 'f', 'c', 'hc', 'hct', 'hcu', 'ac', 'act', 'acq', 'ahc', 'ahct', 'lv', 'lvc',
		'lvx', 'lvq', 'alvc', 'avc', 'auc', 'aup', 'abt', 'bct', 'fct', 'vhc', 'vhct', 'lcx' ];

	/** N26: series and function number of a 74/54 logic IC type, as `LogicPart::of()`, or null. */
	function logicPart( word ) {
		var teile = /^[a-z]{0,3}(74|54)([a-z]{0,4}?)((?:[123]g)?\d{2,5})[a-z]{0,3}\d{0,3}$/.exec( word.trim().toLowerCase() );

		return teile && FAMILIES.indexOf( teile[ 2 ] ) !== -1 ? { series: teile[ 1 ], number: teile[ 3 ] } : null;
	}

	/**
	 * D-1357: «contains», ignoring case, «*» for any characters, every word in any order — the same rule as
	 * `src/Core/Listing/Wildcard.php`, which the server uses; change both or neither.
	 */
	function searchWords( term ) {
		return canonical( term ).trim().split( /[\s\u00A0\u2009\u202F]+/ ).filter( function ( word ) {
			return word !== '';
		} );
	}

	function matches( text, term ) {
		return searchWords( term ).every( function ( word ) {
			return holdsWord( text, word );
		} );
	}

	function holdsWord( text, term ) {
		var at = 0;
		var haystack = canonical( text );

		// *N26 (Plan 2.0): a logic IC type also finds the same function in another family, as `LogicPart`.*
		if ( term.indexOf( '*' ) === -1 && logicPart( term ) && haystack.split( /[^\p{L}\p{N}]+/u ).some( function ( word ) {
			var other = logicPart( word );
			var asked = logicPart( term );

			return other !== null && other.series === asked.series && other.number === asked.number;
		} ) ) {
			return true;
		}

		return term.trim().split( '*' ).every( function ( part ) {
			part = canonical( part );

			if ( part === '' ) {
				return true;
			}

			var found = haystack.indexOf( part, at );

			if ( found === -1 ) {
				return false;
			}

			at = found + part.length;

			return true;
		} );
	}

	/**
	 * D-1357: the page's own search (`ListPage::searchBox()`, a form with `s`) for a list on the page itself, not in a row's
	 * details; null where there is none. His word 2026-11-14: «Die Filterzeile oben … scheint nicht zu funktionieren» — a
	 * list that waits for a search (D-1147) or pages has rows the bar cannot see, so its term goes to the server.
	 */
	function serverSearchOf( table, position ) {
		if ( String( position ) !== '0' ) {
			return null;
		}

		var field = ( table.closest( '.wrap' ) || document ).querySelector( 'p.search-box input[name="s"]' );

		return field && field.form ? field : null;
	}

	function isMore( row ) {
		if ( row.classList.contains( 'taxmod-list-details' ) || row.classList.contains( 'taxmod-list-more' ) ) {
			return true;
		}

		return ! row.classList.contains( 'no-items' ) && !! row.querySelector( ':scope > td[colspan]:not([colspan="1"])' );
	}

	/** The rows of the body, each with the rows that belong to it. */
	function unitsOf( body ) {
		var units = [];

		Array.prototype.forEach.call( body.rows, function ( row ) {
			if ( row.classList.contains( 'taxmod-list-group' ) || row.classList.contains( 'taxmod-list-prompt' ) || row.classList.contains( 'no-items' ) ) {
				return;
			}

			if ( units.length && isMore( row ) ) {
				units[ units.length - 1 ].rows.push( row );

				return;
			}

			units.push( { rows: [ row ], at: units.length } );
		} );

		return units;
	}

	function cellText( unit, index ) {
		var cell = unit.rows[ 0 ].cells[ index ];

		if ( ! cell ) {
			return '';
		}

		var marked = cell.querySelector( '[data-taxmod-sort]' );

		return marked ? marked.getAttribute( 'data-taxmod-sort' ).replace( /\s+/g, ' ' ).trim() : spaced( cell );
	}

	/**
	 * Earth r82 (30.12.): a cell's text with a space where a line breaks — «10<br><span>2 gebucht</span>» read «102 gebucht».
	 */
	function spaced( cell ) {
		var copy = cell.cloneNode( true );

		copy.querySelectorAll( 'br' ).forEach( function ( br ) {
			br.replaceWith( ' ' );
		} );
		copy.querySelectorAll( 'div, p, li, ul, ol, table, tr, td, th' ).forEach( function ( block ) {
			block.append( ' ' );
		} );

		return copy.textContent.replace( /\s+/g, ' ' ).trim();
	}

	/**
	 * Earth r81 (30.12.): what the cell shows, without the sort value a date cell carries («2026-12-30» behind «30. Dezember 2026»)
	 * — the head's own filter row reads what one sees as well, «Dezember» and «30.12.» find the date.
	 */
	function shownText( unit, index ) {
		var cell = unit.rows[ 0 ].cells[ index ];

		return cell ? spaced( cell ) : '';
	}

	/** A date (2026-11-07, 07.11.2026, with a time or not) or a number (1.234,5 · 12 Stk · #42) as a number; else null. */
	function asNumber( text ) {
		var m = text.match( /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/ ) || null;

		if ( m ) {
			return Date.UTC( +m[ 1 ], +m[ 2 ] - 1, +m[ 3 ], +( m[ 4 ] || 0 ), +( m[ 5 ] || 0 ) );
		}

		m = text.match( /^(\d{1,2})\.(\d{1,2})\.(\d{4})(?:,?\s+(\d{1,2}):(\d{2}))?/ );

		if ( m ) {
			return Date.UTC( +m[ 3 ], +m[ 2 ] - 1, +m[ 1 ], +( m[ 4 ] || 0 ), +( m[ 5 ] || 0 ) );
		}

		m = text.replace( /^[#€$\s]+/, '' ).match( /^-?\d{1,3}(?:\.\d{3})+(?:,\d+)?(?!\d)|^-?\d+(?:[,.]\d+)?/ );

		return m ? parseFloat( m[ 0 ].replace( /\.(?=\d{3}(?!\d))/g, '' ).replace( ',', '.' ) ) : null;
	}

	function comparer( units, index ) {
		var values = units.map( function ( unit ) {
			return cellText( unit, index );
		} );
		var numbers = values.map( asNumber );
		var numeric = values.every( function ( value, i ) {
			return value === '' || value === '—' || numbers[ i ] !== null;
		} );
		var keyed = new Map();

		units.forEach( function ( unit, i ) {
			keyed.set( unit, { text: values[ i ], number: numbers[ i ] } );
		} );

		return function ( a, b ) {
			var x = keyed.get( a ), y = keyed.get( b );
			var text = x.text.localeCompare( y.text, undefined, { numeric: true, sensitivity: 'base' } );

			if ( numeric ) {
				if ( x.number === null || y.number === null ) {
					return ( x.number === null ) - ( y.number === null ) || text;
				}

				return x.number - y.number || text;
			}

			return text;
		};
	}

	/**
	 * D-1462: the one rule for a column filter, as `FilterTerm` in the core — a number column also reads `2`, `>2`, `<2`, `>=2`,
	 * `<=2` and `2-10`; anything else is «contains». Change both or neither (`list-head-check` runs the same cases through both).
	 */
	var NUMBER = '-?\\d+(?:[.,]\\d+)?';

	function decimal( text ) {
		return parseFloat( text.replace( ',', '.' ) );
	}

	function rangeOf( term ) {
		term = term.trim();

		var m = term.match( new RegExp( '^(' + NUMBER + ')\\s*(?:-|–|\\.\\.)\\s*(' + NUMBER + ')$' ) );

		if ( m ) {
			return [ '-', decimal( m[ 1 ] ), decimal( m[ 2 ] ) ];
		}

		m = term.match( new RegExp( '^(>=|<=|>|<|=)?\\s*(' + NUMBER + ')$' ) );

		return m ? [ m[ 1 ] || '=', decimal( m[ 2 ] ), decimal( m[ 2 ] ) ] : null;
	}

	function numberOf( text ) {
		var m = text.trim().replace( /^[#€$\s]+/, '' ).match( /^-?\d{1,3}(?:\.\d{3})+(?:,\d+)?(?!\d)|^-?\d+(?:[,.]\d+)?/ );

		return m ? parseFloat( m[ 0 ].replace( /\.(?=\d{3}(?!\d))/g, '' ).replace( ',', '.' ) ) : null;
	}

	var MONTHS = { januar: 1, january: 1, jan: 1, februar: 2, february: 2, feb: 2, 'märz': 3, maerz: 3, march: 3, 'mär': 3, mar: 3, april: 4, apr: 4,
		mai: 5, may: 5, juni: 6, june: 6, jun: 6, juli: 7, july: 7, jul: 7, august: 8, aug: 8, september: 9, sept: 9, sep: 9,
		oktober: 10, october: 10, okt: 10, oct: 10, november: 11, nov: 11, dezember: 12, december: 12, dez: 12, dec: 12 };

	/**
	 * Stefan 30.12. («Auf 30. Dezember … das scheint nicht zu klappen»): a date written out («30. Dezember 2026») is also read as
	 * «30.12.2026» and «30.12.26», day and month with and without a leading zero, so the head's own filter finds it by «30.12.».
	 */
	function datesOf( text ) {
		var out = [];
		var iso = text.match( /^(\d{4})-(\d{2})-(\d{2})/ );

		if ( iso ) {
			text = +iso[ 3 ] + '. ' + [ 'januar', 'februar', 'märz', 'april', 'mai', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'dezember' ][ +iso[ 2 ] - 1 ] + ' ' + iso[ 1 ];
		}

		text.replace( /(\d{1,2})\.?\s+([A-Za-zÄÖÜäöü]+)\.?\s*(\d{4})?/g, function ( all, day, name, year ) {
			var month = MONTHS[ name.toLowerCase() ];

			if ( month ) {
				var pad = function ( n ) {
					return ( n < 10 ? '0' : '' ) + n;
				};
				[ String( +day ), pad( +day ) ].forEach( function ( d ) {
					[ String( month ), pad( month ) ].forEach( function ( m ) {
						out.push( d + '.' + m + '.' + ( year || '' ) );

						if ( year ) {
							out.push( d + '.' + m + '.' + year.slice( 2 ) );
						}
					} );
				} );
			}

			return all;
		} );

		return out;
	}

	function filterMatches( text, term, number, own ) {
		term = term.trim();

		if ( term === '' ) {
			return true;
		}

		// Only the head's own row reads dates: a server box keeps the core's `FilterTerm`, the same rows here and there.
		var textual = function () {
			return matches( text, term ) || ( !! own && /^\d{1,2}\.\d{1,2}\.(\d{2}|\d{4})?$/.test( term ) && datesOf( text ).some( function ( date ) {
				return date.indexOf( term ) === 0;
			} ) );
		};
		// Earth r82 (30.12.): the head's own row has no names, so no column was known as a number and «>5», «1-2» found nothing.
		// There a range is tried on a cell that starts with a number, and the words as before where it does not hold.
		var range = number || own ? rangeOf( term ) : null;

		if ( ! range ) {
			return textual();
		}

		var value = numberOf( text );

		if ( value === null ) {
			return !! own && textual();
		}

		if ( own ) {
			return inRange( value, range ) || textual();
		}

		return inRange( value, range );
	}

	function inRange( value, range ) {
		switch ( range[ 0 ] ) {
			case '>': return value > range[ 1 ];
			case '<': return value < range[ 1 ];
			case '>=': return value >= range[ 1 ];
			case '<=': return value <= range[ 1 ];
			case '-': return value >= Math.min( range[ 1 ], range[ 2 ] ) && value <= Math.max( range[ 1 ], range[ 2 ] );
			default: return value === range[ 1 ];
		}
	}

	/** The search form's question as name → value; the controls that join it with `form=` count. */
	function questionOf( form ) {
		var question = {};

		new FormData( form ).forEach( function ( value, name ) {
			if ( typeof value === 'string' && name !== 'paged' && name !== 'orderby' && name !== 'order' ) {
				question[ name ] = value.trim();
			}
		} );

		return question;
	}

	/**
	 * D-1462: whether the rows the server drew answer `now` as well — the server marked them complete (every hit stands on this
	 * page) and `now` only narrows what they answered: the same choices, a search and text filters that hold the old term, a
	 * number filter set where none was. Anything else is the server's.
	 */
	function narrows( then, now, numbers ) {
		var names = Object.keys( then ).concat( Object.keys( now ) );

		return names.every( function ( name ) {
			var old = then[ name ] || '';
			var fresh = now[ name ] || '';

			if ( old === fresh || old === '' && ( name === 's' || /^f\[/.test( name ) ) ) {
				return true;
			}

			if ( name === 's' || ( /^f\[/.test( name ) && ! numbers[ name ] ) ) {
				return canonical( fresh ).indexOf( canonical( old ) ) !== -1;
			}

			return false;
		} );
	}

	// The list stands in its rolling frame (Table::list); what belongs above the list stands above the frame.
	function frame( table ) {
		var parent = table.parentElement;

		return parent && parent.classList.contains( 'taxmod-table-scroll' ) ? parent : table;
	}

	/**
	 * Stefan 30.12. («oben die Toolbar zweizeilig mittlerweile wieder», Eingebucht): a form with nothing to see — hidden fields and
	 * a default button only, as the receipt form between its bar and its list — stands between the bar and the list without
	 * parting them; the head took it for «no bar» and drew a second one below.
	 */
	function unseen( node ) {
		return node.tagName === 'FORM' && Array.prototype.every.call( node.children, function ( child ) {
			return child.hidden || ( child.tagName === 'INPUT' && child.type === 'hidden' ) || child.getAttribute( 'aria-hidden' ) === 'true';
		} );
	}

	function precedingNav( table ) {
		var above = frame( table ).previousElementSibling;

		while ( above && ( above.tagName === 'STYLE' || above.tagName === 'SCRIPT' || unseen( above ) ) ) {
			above = above.previousElementSibling;
		}

		return above && above.classList.contains( 'tablenav' ) && above.classList.contains( 'top' ) ? above : null;
	}

	function enhance( table, position ) {
		if ( table.dataset.taxmodHead ) {
			return;
		}

		table.dataset.taxmodHead = '1';

		var head = table.tHead && table.tHead.rows[ 0 ];
		var body = table.tBodies[ 0 ];

		if ( ! head || ! body ) {
			return;
		}

		var span = head.cells.length;
		var columns = [];

		Array.prototype.forEach.call( head.cells, function ( cell, index ) {
			// A list without ticks (`Table::list(…, ticks: false)`) starts with its first column, not the checkbox.
			if ( ( index === 0 && ! table.hasAttribute( 'data-taxmod-no-ticks' ) ) || index === span - 1 || cell.classList.contains( 'check-column' ) ) {
				return;
			}

			var label = cell.textContent.replace( ' •', '' ).replace( /\s+/g, ' ' ).trim();

			if ( label !== '' ) {
				var link = cell.querySelector( 'a[href]' );
				columns.push( { index: index, label: label, cell: cell, server: !! link, key: link ? new URL( link.href, location.href ).searchParams.get( 'orderby' ) || '' : '' } );
			}
		} );

		if ( ! columns.length ) {
			return;
		}

		var key = 'taxmod-list:' + word( 'user', '' ) + ':' + location.pathname + ':' + ( new URLSearchParams( location.search ).get( 'page' ) || '' ) + ':'
			+ ( new URLSearchParams( location.search ).get( 'tab' ) || '' ) + ':' + position;
		var state = load( key );
		var all = unitsOf( body );
		var serverFilter = table.tHead.querySelector( '.taxmod-filter-row:not(.taxmod-filter-row-client)' );
		var server = serverSearchOf( table, position );
		var form = server ? server.form : null;
		// D-1462: every hit of the server's answer stands on this page, so narrowing and sorting it needs no server.
		var complete = table.hasAttribute( 'data-taxmod-complete' );
		var then = form ? questionOf( form ) : {};
		var nav = precedingNav( table );
		var numbers = {};
		var filters = [];
		var search = server;

		// The server's filter row: each box filters its column; a number box by number.
		if ( serverFilter ) {
			Array.prototype.forEach.call( serverFilter.querySelectorAll( 'input[name^="f["]' ), function ( input ) {
				input.dataset.column = String( input.closest( 'td' ).cellIndex );
				numbers[ input.name ] = input.hasAttribute( 'data-taxmod-number' );
				filters.push( input );
			} );
		}

		// Without a search of the server's, one of the head's own, standing where the server's stands: right, above the bar.
		if ( ! server ) {
			var box = element( 'p', 'search-box taxmod-list-head-search-box' );
			search = element( 'input', 'taxmod-list-head-search' );
			search.type = 'search';
			search.placeholder = word( 'search', 'Filter the whole table …' );
			search.setAttribute( 'aria-label', word( 'search', 'Filter the whole table …' ) );
			search.addEventListener( 'input', draw );
			box.appendChild( search );

			if ( nav ) {
				// In the bar's row, on the right, before the count (D-1462).
				( nav.querySelector( '.tablenav-pages' ) || nav.lastElementChild ).before( box );
			} else {
				frame( table ).before( box );
			}
		}

		// A filter row of its own where the server draws none.
		if ( ! serverFilter ) {
			var row = element( 'tr', 'taxmod-filter-row taxmod-filter-row-client' );
			row.hidden = true;
			Array.prototype.forEach.call( head.cells, function ( cell, index ) {
				var td = element( 'td' );
				var column = columns.filter( function ( c ) {
					return c.index === index;
				} )[ 0 ];

				if ( column ) {
					var input = element( 'input' );
					input.type = 'search';
					input.setAttribute( 'aria-label', word( 'filterColumn', 'Filter %s' ).replace( '%s', column.label ) );
					input.dataset.column = String( index );
					input.addEventListener( 'input', draw );
					filters.push( input );
					td.appendChild( input );
				}

				row.appendChild( td );
			} );
			head.after( row );
		}

		// D-1462 (his choice B): «Group by» stands in the menu «Columns», so the bar keeps one row.
		var groupLabel = element( 'label', 'taxmod-list-head-group' );
		var group = element( 'select' );
		group.appendChild( new Option( word( 'noGroup', 'No grouping' ), '' ) );
		columns.forEach( function ( column ) {
			group.appendChild( new Option( column.label, String( column.index ) ) );
		} );
		groupLabel.append( word( 'group', 'Group by' ) + ' ', group );

		var bar = null;
		var menu = nav ? nav.querySelector( '.taxmod-columns .taxmod-columns-panel' ) : null;
		var actions = nav ? null : element( 'div', 'alignleft actions' );

		// Stefan 30.12. («oben die Toolbar zweizeilig mittlerweile wieder»): where the head draws the menu «Columns» itself, «Group
		// by» goes into that menu as into the server's — the choice beside it in the bar pushed the bar into a second row.
		var ownMenu = ! menu && nav && columns.length > 1;

		if ( menu ) {
			menu.prepend( groupLabel );
		} else if ( ownMenu ) {
			// Put into the panel below, once it is drawn.
		} else if ( nav ) {
			// Architecture gate 19.11.: in the bar the word is not left standing beside the choice — it goes into the choice itself.
			groupLabel.textContent = '';
			group.title = word( 'group', 'Group by' );
			group.setAttribute( 'aria-label', group.title );
			Array.prototype.forEach.call( group.options, function ( option ) {
				option.textContent = option.value === '' ? option.textContent : group.title + ': ' + option.textContent;
			} );
			groupLabel.appendChild( group );
			actions = element( 'div', 'alignleft actions' );
			actions.appendChild( groupLabel );
			( nav.querySelector( '.tablenav-pages' ) || nav.lastElementChild ).before( actions );
		} else {
			bar = element( 'div', 'tablenav top taxmod-list-head' );
			bar.appendChild( actions );
			actions.appendChild( groupLabel );
		}

		// Plan 2.0 (Stefan 23.12.: «Einblenden und Ausblenden von Spalten, das ist 'n gutes Ding»): a list whose server draws no
		// menu «Columns» gets one here — every column can be hidden and shown, the choice stays per user and list, «Starting set»
		// shows all again. Provisional: kept in this browser.
		var hidden = Array.isArray( state.hidden ) ? state.hidden.slice() : [];
		var applyHidden = function () {
			Array.prototype.forEach.call( table.rows, function ( row ) {
				if ( row.cells.length !== span ) {
					return;
				}

				columns.forEach( function ( column ) {
					var cell = row.cells[ column.index ];

					if ( cell ) {
						cell.classList.toggle( 'taxmod-column-off', hidden.indexOf( column.label ) !== -1 );
					}
				} );
			} );
		};
		var keep = function () {
			save( key, { sort: state.fromServer ? undefined : state.sort, desc: state.desc, group: state.group, hidden: hidden } );
		};

		if ( ! menu && columns.length > 1 ) {
			var chooser = element( 'details', 'taxmod-columns alignleft actions' );
			var panel = element( 'div', 'taxmod-columns-panel' );
			chooser.appendChild( element( 'summary', 'button', word( 'columns', 'Columns' ) ) );

			if ( ownMenu ) {
				panel.appendChild( groupLabel );
			}
			columns.forEach( function ( column ) {
				var box = element( 'input' );
				var line = element( 'label', 'taxmod-block taxmod-nowrap' );
				box.type = 'checkbox';
				box.checked = hidden.indexOf( column.label ) === -1;
				box.addEventListener( 'change', function () {
					hidden = hidden.filter( function ( label ) {
						return label !== column.label;
					} );

					if ( ! box.checked ) {
						hidden.push( column.label );
					}

					keep();
					applyHidden();
				} );
				line.append( box, ' ' + column.label );
				panel.appendChild( line );
			} );
			var acts = element( 'p', 'taxmod-columns-acts' );
			var reset = element( 'button', 'button button-small', word( 'startingSet', 'Starting set' ) );
			reset.type = 'button';
			reset.addEventListener( 'click', function () {
				hidden = [];
				panel.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( box ) {
					box.checked = true;
				} );
				keep();
				applyHidden();
			} );
			acts.appendChild( reset );
			panel.appendChild( acts );
			chooser.appendChild( panel );

			if ( ! actions ) {
				actions = element( 'div', 'alignleft actions' );
				( nav.querySelector( '.tablenav-pages' ) || nav.lastElementChild ).before( actions );
			}

			actions.appendChild( chooser );
		}

		applyHidden();

		// N9 (Plan 2.0): «Export CSV» in the menu «Columns» of every list — the rows as they stand (search, filter, sort) and the
		// columns shown, without ticks and actions; «;» and a byte order mark, so a German spreadsheet opens it as it is.
		var columnsPanel = nav ? nav.querySelector( '.taxmod-columns .taxmod-columns-panel' ) : null;

		if ( columnsPanel && ! columnsPanel.querySelector( '.taxmod-columns-csv' ) ) {
			var csv = element( 'button', 'button button-small taxmod-columns-csv', word( 'csv', 'Export CSV' ) );
			csv.type = 'button';
			csv.addEventListener( 'click', function () {
				var shown = columns.filter( function ( column ) {
					return hidden.indexOf( column.label ) === -1 && ! column.cell.classList.contains( 'taxmod-column-off' );
				} );
				var quote = function ( text ) {
					text = String( text ).replace( /\s+/g, ' ' ).trim();

					return /[";\n]/.test( text ) ? '"' + text.replace( /"/g, '""' ) + '"' : text;
				};
				var lines = [ shown.map( function ( column ) {
					return quote( column.label );
				} ).join( ';' ) ];

				Array.prototype.forEach.call( body.rows, function ( row ) {
					if ( row.hidden || row.classList.contains( 'no-items' ) || row.classList.contains( 'taxmod-list-details' ) || row.classList.contains( 'taxmod-list-more' ) || ! row.cells[ shown.length ? shown[ 0 ].index : 0 ] ) {
						return;
					}

					lines.push( shown.map( function ( column ) {
						var cell = row.cells[ column.index ];

						var copy = cell ? cell.cloneNode( true ) : null;

						// *What only a screen reader hears («Öffnet in neuem Tab») is no value.*
						if ( copy ) {
							copy.querySelectorAll( '.screen-reader-text' ).forEach( function ( hint ) {
								hint.remove();
							} );
						}

						return quote( copy ? copy.textContent || '' : '' );
					} ).join( ';' ) );
				} );

				var link = element( 'a' );
				link.href = URL.createObjectURL( new Blob( [ '\ufeff' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } ) );
				link.download = ( ( document.querySelector( '.taxmod-masthead-screen' ) || {} ).textContent || 'liste' ).trim().replace( /[^\w\u00C0-\u017F-]+/g, '-' ) + '-' + new Date().toISOString().slice( 0, 10 ) + '.csv';
				document.body.appendChild( link );
				link.click();
				link.remove();
				window.setTimeout( function () {
					URL.revokeObjectURL( link.href );
				}, 1000 );
			} );
			( columnsPanel.querySelector( '.taxmod-columns-acts' ) || columnsPanel ).appendChild( csv );
		}

		if ( ! serverFilter ) {
			if ( ! actions ) {
				actions = element( 'div', 'alignleft actions' );
				( nav.querySelector( '.tablenav-pages' ) || nav.lastElementChild ).before( actions );
			}

			// D-1500: the same icon square as the server's filter switch (ListPage::filterToggle), the word as tooltip.
			var toggle = element( 'button', 'button taxmod-square' );
			toggle.type = 'button';
			toggle.title = word( 'filterRow', 'Filter row' );
			toggle.setAttribute( 'aria-label', toggle.title );
			toggle.appendChild( element( 'span', 'dashicons dashicons-filter' ) );
			toggle.addEventListener( 'click', function () {
				var own = table.tHead.querySelector( '.taxmod-filter-row-client' );
				own.hidden = ! own.hidden;
				toggle.setAttribute( 'aria-expanded', String( ! own.hidden ) );

				if ( own.hidden ) {
					filters.forEach( function ( input ) {
						input.value = '';
					} );
					draw();
				}
			} );
			toggle.setAttribute( 'aria-expanded', 'false' );
			actions.appendChild( toggle );
		}

		var total = nav ? nav.querySelector( '.displaying-num' ) : null;
		var count = total || element( 'span', 'taxmod-list-head-count displaying-num' );
		var said = count.textContent;

		if ( bar ) {
			var pages = element( 'div', 'tablenav-pages one-page' );
			pages.appendChild( count );
			bar.append( pages, element( 'br', 'clear' ) );
		} else if ( ! total ) {
			nav.appendChild( count );
		}

		// Every column head sorts: on the page, or — where the server sorts and its answer is not all here — by the server.
		columns.forEach( function ( column ) {
			var cell = column.cell;

			if ( column.server ) {
				if ( cell.classList.contains( 'sorted' ) ) {
					state.sort = column.index;
					state.desc = cell.classList.contains( 'desc' );
					state.fromServer = true;
				}

				// A property, not a listener: a head put in place again keeps this link, and one click asks once.
				cell.querySelector( 'a[href]' ).onclick = function ( event ) {
					event.preventDefault();

					// Not all here: the server sorts, and the page is put in place without loading (D-1408).
					if ( ! complete ) {
						if ( window.taxmodShow ) {
							window.taxmodShow( this.href );
						} else {
							location.href = this.href;
						}

						return;
					}

					sortBy( column );
				};

				return;
			}

			var link = element( 'a' );
			link.href = '#';
			link.append( element( 'span', '', column.label ) );
			var indicators = element( 'span', 'sorting-indicators' );
			indicators.append( element( 'span', 'sorting-indicator asc' ), element( 'span', 'sorting-indicator desc' ) );
			link.append( indicators );
			cell.textContent = '';
			cell.appendChild( link );
			cell.classList.add( 'sortable', 'desc' );
			link.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				sortBy( column );
			} );
		} );

		function sortBy( column ) {
			state.desc = state.sort === column.index ? ! state.desc : false;
			state.sort = column.index;
			state.fromServer = false;

			if ( ! column.server ) {
				save( key, { sort: state.sort, desc: state.desc, group: state.group, hidden: hidden } );
			}

			draw();
			remember();
		}

		group.value = state.group !== undefined && columns.some( function ( c ) {
			return String( c.index ) === String( state.group );
		} ) ? String( state.group ) : '';
		group.addEventListener( 'change', function () {
			state.group = group.value === '' ? undefined : +group.value;
			keep();
			draw();
		} );

		/** D-1462: what the page shows stands in its address, so a reload or «back» brings it again — without loading (D-1408). */
		function remember() {
			if ( ! form ) {
				return;
			}

			var url = new URL( location.href );
			var question = questionOf( form );

			Object.keys( question ).forEach( function ( name ) {
				if ( name === 's' || /^f\[/.test( name ) ) {
					if ( question[ name ] === '' ) {
						url.searchParams.delete( name );
					} else {
						url.searchParams.set( name, question[ name ] );
					}
				}
			} );

			var sorted = columns.filter( function ( c ) {
				return c.index === state.sort && c.server;
			} )[ 0 ];

			if ( sorted && ! state.fromServer ) {
				url.searchParams.set( 'orderby', sorted.key );
				url.searchParams.set( 'order', state.desc ? 'desc' : 'asc' );
			}

			url.searchParams.delete( 'paged' );
			history.replaceState( history.state, '', url.toString() );
		}

		var waiting = null;

		/** One field, one meaning (D-1462): the same answer whether the page narrows it or the server is asked. */
		function changed( now ) {
			clearTimeout( waiting );

			if ( complete && narrows( then, questionOf( form ), numbers ) ) {
				draw();
				remember();

				return;
			}

			var ask = function () {
				var url = new URL( form.getAttribute( 'action' ) || location.href, location.href );
				var query = new URLSearchParams();

				// An empty box asks nothing; it stays out of the address.
				new FormData( form ).forEach( function ( value, name ) {
					if ( typeof value === 'string' && ( value.trim() !== '' || ! ( name === 's' || /^f\[/.test( name ) ) ) ) {
						query.append( name, value );
					}
				} );
				url.search = query.toString();

				if ( window.taxmodShow ) {
					window.taxmodShow( url.toString() );
				} else {
					location.href = url.toString();
				}
			};

			if ( now ) {
				ask();
			} else {
				waiting = setTimeout( ask, 400 );
			}
		}

		if ( form ) {
			form.taxmodHead = changed;
		}

		var collapsed = {};

		// The terms the drawn rows are narrowed by here: all of them where the page answers, none while the server is asked.
		function local() {
			return ! form || ( complete && narrows( then, questionOf( form ), numbers ) );
		}

		function textsOf( unit ) {
			var marked = unit.rows[ 0 ].getAttribute( 'data-taxmod-text' );

			if ( marked !== null ) {
				return marked.split( '\u001f' );
			}

			return columns.map( function ( column ) {
				return cellText( unit, column.index );
			} );
		}

		function draw() {
			var narrowing = local();
			var needle = narrowing && search ? search.value.trim() : '';
			// Stefan 30.12. («Der Kopffilter scheint allgemein nicht mehr zu funktionieren»): the head's own filter row (no name,
			// the server never hears of it) narrows the drawn rows always — it was left out whenever the page had a search of the
			// server's and was not marked complete, that is on nearly every list. The server's boxes (`f[…]`) only where it answers.
			var active = filters.filter( function ( input ) {
				return input.value.trim() !== '' && ( narrowing || ! input.name );
			} );
			var units = all.slice();
			var byPage = typeof state.sort === 'number' && ! state.fromServer && columns.some( function ( c ) {
				return c.index === state.sort && ( ! c.server || complete );
			} );

			if ( byPage ) {
				var by = comparer( units, state.sort );
				units.sort( function ( a, b ) {
					return ( state.desc ? -1 : 1 ) * by( a, b ) || a.at - b.at;
				} );
			}

			columns.forEach( function ( column ) {
				if ( column.server && ! complete ) {
					return;
				}

				var sorted = state.sort === column.index;
				column.cell.classList.toggle( 'sorted', sorted );
				column.cell.classList.toggle( 'sortable', ! sorted );
				column.cell.classList.toggle( 'asc', sorted && ! state.desc );
				column.cell.classList.toggle( 'desc', ! sorted || !! state.desc );
			} );

			var groupBy = group.value === '' ? null : +group.value;

			if ( groupBy !== null ) {
				var byGroup = comparer( units, groupBy );
				units = units.map( function ( unit, i ) {
					return { unit: unit, i: i };
				} ).sort( function ( a, b ) {
					return byGroup( a.unit, b.unit ) || a.i - b.i;
				} ).map( function ( pair ) {
					return pair.unit;
				} );
			}

			body.querySelectorAll( ':scope > tr.taxmod-list-group' ).forEach( function ( row ) {
				row.remove();
			} );

			var shown = 0;
			var current = null;
			var header = null;
			var inGroup = 0;
			var fragment = document.createDocumentFragment();
			var close = function () {
				if ( header ) {
					header.querySelector( '.taxmod-list-group-count' ).textContent = '(' + inGroup + ')';
					header.hidden = inGroup === 0;
				}
			};

			units.forEach( function ( unit ) {
				// As `ListView::holdsEveryWord()`: each word of the search in some cell, «10k THT» across name and group.
				var texts = textsOf( unit );
				var keep = searchWords( needle ).every( function ( word ) {
					return texts.some( function ( text ) {
						return matches( text, word );
					} );
				} ) && active.every( function ( input ) {
					var column = +input.dataset.column;

					return filterMatches( cellText( unit, column ), input.value, numbers[ input.name ] || false, ! input.name )
						|| ( ! input.name && filterMatches( shownText( unit, column ), input.value, false, true ) );
				} );

				if ( groupBy !== null ) {
					var value = cellText( unit, groupBy );

					if ( header === null || value !== current ) {
						close();
						current = value;
						inGroup = 0;
						header = element( 'tr', 'taxmod-list-group' );
						var td = element( 'td' );
						td.colSpan = span;
						var button = element( 'button', 'taxmod-list-group-toggle' );
						button.type = 'button';
						button.setAttribute( 'aria-expanded', String( ! collapsed[ value ] ) );
						button.append( element( 'span', 'dashicons dashicons-arrow-down-alt2' ), element( 'strong', '', value === '' ? word( 'empty', '(empty)' ) : value ), ' ', element( 'span', 'taxmod-list-group-count' ) );
						button.addEventListener( 'click', ( function ( name ) {
							return function () {
								collapsed[ name ] = ! collapsed[ name ];
								draw();
							};
						} )( value ) );
						td.appendChild( button );
						header.appendChild( td );
						fragment.appendChild( header );
					}

					if ( keep ) {
						inGroup++;
					}
				}

				var open = keep && ! ( groupBy !== null && collapsed[ current ] );

				unit.rows.forEach( function ( row, i ) {
					if ( i === 0 ) {
						row.hidden = ! open;
					} else if ( ! open ) {
						row.dataset.taxmodWasHidden = row.dataset.taxmodWasHidden || String( row.hidden );
						row.hidden = true;
					} else if ( row.dataset.taxmodWasHidden !== undefined ) {
						row.hidden = row.dataset.taxmodWasHidden === 'true';
						delete row.dataset.taxmodWasHidden;
					}

					fragment.appendChild( row );
				} );

				if ( ! keep ) {
					// A row the filter hides is no longer ticked: a bulk action reaches only what one sees.
					unit.rows[ 0 ].querySelectorAll( 'input[type="checkbox"]:checked' ).forEach( function ( box ) {
						box.checked = false;
					} );
				}

				if ( keep ) {
					shown++;
				}
			} );
			close();

			var prompt = body.querySelector( ':scope > tr.taxmod-list-prompt, :scope > tr.no-items' );
			body.appendChild( fragment );

			if ( prompt ) {
				body.appendChild( prompt );
			}

			table.classList.toggle( 'taxmod-list-grouped', groupBy !== null );
			// Stefan 30.12.: a list of several pages says that the head's own filter narrows this page only.
			var onePage = ! nav || ! nav.querySelector( '.pagination-links' ) || complete;
			count.textContent = shown === all.length ? said : word( onePage ? 'count' : 'countPage', onePage ? '%1$d of %2$d' : '%1$d of %2$d on this page' )
				.replace( '%1$d', shown ).replace( '%2$d', all.length );
		}

		if ( bar ) {
			if ( all.length < 2 ) {
				// Nothing to sort or group by: the head still sorts once rows come, the bar waits.
				bar.hidden = true;

				if ( ! server ) {
					search.parentNode.hidden = true;
				}
			}

			frame( table ).before( bar );
		}

		draw();
	}

	// D-1462: the search form and its filter row answer through the head of their list — typing, Enter and «Filter» alike.
	document.addEventListener( 'input', function ( event ) {
		var field = event.target;
		var form = field && field.form;

		if ( form && form.taxmodHead && ( field.name === 's' || /^f\[/.test( field.name || '' ) ) ) {
			form.taxmodHead( false );
		}
	} );

	// Plan 2.0 (found 23.12.): a list page may draw the menu «Columns» inside its own form (the Lager's bulk form), where the
	// browser drops the inner form — «Apply» then sent the outer form and the choice was lost. The panel's fields go out in a
	// form of their own instead.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '.taxmod-columns-panel input[type=submit]' ) : null;
		var panel = button ? button.closest( '.taxmod-columns-panel' ) : null;

		if ( ! panel ) {
			return;
		}

		event.preventDefault();
		var own = document.createElement( 'form' );
		own.method = 'post';
		own.action = panel.getAttribute( 'data-action' ) || '';
		own.hidden = true;
		panel.querySelectorAll( 'input' ).forEach( function ( input ) {
			if ( ( input.type === 'checkbox' && ! input.checked ) || input.type === 'submit' ) {
				return;
			}

			var copy = document.createElement( 'input' );
			copy.type = 'hidden';
			copy.name = input.name;
			copy.value = input.value;
			own.appendChild( copy );
		} );
		var pressed = document.createElement( 'input' );
		pressed.type = 'hidden';
		pressed.name = button.name;
		pressed.value = button.value;
		own.appendChild( pressed );
		// *Inside the page and sent as a submit: live.js answers it in place, the page does not load (Stefan 24.12. «nicht neu laden»).*
		( document.querySelector( '#wpbody-content .wrap' ) || document.querySelector( '.wrap' ) || document.body ).appendChild( own );

		// *A click on its own button fires the submit event the live forms listen for; a script's submit would load the page.*
		var send = document.createElement( 'button' );
		send.type   = 'submit';
		send.hidden = true;
		own.appendChild( send );
		send.click();
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( form && form.taxmodHead && form.method.toLowerCase() === 'get' ) {
			event.preventDefault();
			form.taxmodHead( true );
		}
	}, true );

	/**
	 * Earth 28.12. (Modeller #1007): a bar without bulk actions (`form.taxmod-no-bulk`) needs no ticks — its list loses the tick
	 * column and «Select all». A list whose ticks drive buttons of their own (any other control naming the form) keeps them.
	 */
	function untick( root ) {
		( root || document ).querySelectorAll( 'form.taxmod-no-bulk[id]' ).forEach( function ( form ) {
			var named = document.querySelectorAll( '[form="' + form.id + '"]' );
			var own = Array.prototype.some.call( named, function ( control ) {
				return ! ( control.type === 'checkbox' && control.name === 'selected[]' );
			} );

			if ( own ) {
				return;
			}

			var tables = [];
			var bar = form.closest( '.taxmod-list-bar' );

			for ( var next = bar ? bar.nextElementSibling : null; next && ! next.classList.contains( 'taxmod-list-bar' ); next = next.nextElementSibling ) {
				var found = next.matches( 'table.taxmod-list' ) ? next : next.querySelector( 'table.taxmod-list' );

				if ( found ) {
					tables.push( found );
					break;
				}
			}

			named.forEach( function ( tick ) {
				var cell = tick.closest( 'th, td' );
				var table = tick.closest( 'table.taxmod-list' );

				if ( cell ) {
					cell.hidden = true;
				}

				if ( table && tables.indexOf( table ) < 0 ) {
					tables.push( table );
				}
			} );

			tables.forEach( function ( table ) {
				table.querySelectorAll( ':scope > thead > tr > .check-column, :scope > tfoot > tr > .check-column' ).forEach( function ( cell ) {
					cell.hidden = true;
				} );
			} );
		} );
	}

	/**
	 * Earth 28.12.: ticks whose form is not on the page at all (a list under a bar without bulk choice, e.g. Nummernkreise,
	 * Fertigung › Projekte/Revisionen) send nowhere — their cells and their table's tick column go.
	 */
	function untickOrphans( root ) {
		( root || document ).querySelectorAll( 'table.taxmod-list input[type="checkbox"][name="selected[]"][form]' ).forEach( function ( tick ) {
			if ( document.getElementById( tick.getAttribute( 'form' ) ) ) {
				return;
			}

			var cell = tick.closest( 'th, td' );
			var table = tick.closest( 'table.taxmod-list' );

			if ( cell ) {
				cell.hidden = true;
			}

			table.querySelectorAll( ':scope > thead > tr > .check-column, :scope > tfoot > tr > .check-column' ).forEach( function ( head ) {
				head.hidden = true;
			} );
		} );
	}

	/**
	 * Earth 28.12. (r14, r15): a list none of whose rows carries a tick — no checkbox in any row's tick cell, whatever its name
	 * (empty cells, or only the «no-items» row) — loses its tick column —
	 * the head and foot cell and each row's first cell, so head and rows keep the same number of columns. Field ticks stay.
	 */
	function untickEmpty( root ) {
		( root || document ).querySelectorAll( 'table.taxmod-list' ).forEach( function ( table ) {
			var heads = table.querySelectorAll( ':scope > thead > tr > .check-column, :scope > tfoot > tr > .check-column' );

			// Earth r15: a row tick is any checkbox in a row's tick cell, whatever its name (purchases[] in goods in, positions[] in demand).
			if ( ! heads.length || table.querySelector( ':scope > tbody > tr > .check-column input[type="checkbox"], :scope > tbody input[type="checkbox"][name="selected[]"]' ) ) {
				return;
			}

			heads.forEach( function ( head ) {
				head.hidden = true;
			} );

			// The head's own rows below it (the filter row this script adds) have their first cell under the tick column too.
			table.querySelectorAll( ':scope > thead > tr, :scope > tfoot > tr' ).forEach( function ( row ) {
				if ( row.firstElementChild && ! row.firstElementChild.hasAttribute( 'colspan' ) ) {
					row.firstElementChild.hidden = true;
				}
			} );

			table.querySelectorAll( ':scope > tbody > tr:not(.taxmod-list-details):not(.no-items)' ).forEach( function ( row ) {
				var first = row.firstElementChild;

				if ( first && ( first.classList.contains( 'check-column' ) || ( first.children.length === 0 && first.textContent.trim() === '' ) ) ) {
					first.hidden = true;
				}
			} );
		} );
	}

	function start( root, prefix ) {
		( root || document ).querySelectorAll( 'table.taxmod-list' ).forEach( function ( table, i ) {
			enhance( table, ( prefix || '' ) + i );
		} );
		untick( root );
		untickOrphans( root );
		untickEmpty( root );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			start();
		} );
	} else {
		start();
	}

	// A list the server answered in place (D-1408, D-1462) has its head again.
	document.addEventListener( 'taxmod:replaced', function ( event ) {
		start( event.target.closest && event.target.closest( '.wrap' ) ? event.target.closest( '.wrap' ) : event.target );
	} );

	// Details drawn on opening (D-1147) may hold a list of their own.
	document.addEventListener( 'taxmod:details', function ( event ) {
		var source = event.target.dataset ? event.target.dataset.source || '' : '';
		start( event.target, 'details-' + source + ':' );
	} );

	// Pages of a list (ListPage::pages): a page link or another size asks the server for that page and puts it in place (D-1408).
	function showPage( url ) {
		if ( window.taxmodShow ) {
			window.taxmodShow( url );
		} else {
			window.location.href = url;
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var link = event.target instanceof Element ? event.target.closest( '.taxmod-list-pages .pagination-links a[href]' ) : null;

		if ( ! link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}

		event.preventDefault();
		showPage( link.href );
	} );

	document.addEventListener( 'change', function ( event ) {
		var choice = event.target;

		if ( ! ( choice instanceof HTMLSelectElement ) || ! choice.classList.contains( 'taxmod-list-per-page-choice' ) || ! choice.value ) {
			return;
		}

		// D-1545 F1: the choice is kept for this list before the page shows it; a failed keep still shows it.
		var size = choice.options[ choice.selectedIndex ].getAttribute( 'data-taxmod-size' ) || '';
		var keep = choice.getAttribute( 'data-taxmod-keep' );
		var url  = choice.value;

		if ( ! keep || ! window.fetch ) {
			showPage( url );

			return;
		}

		window.fetch( keep, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( { list: choice.getAttribute( 'data-taxmod-list' ) || '', size: size } ) } )
			.catch( function () {} )
			.then( function () {
				showPage( url );
			} );
	} );
}() );
