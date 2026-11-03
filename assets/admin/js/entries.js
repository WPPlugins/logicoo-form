/**
 * Risposte ricevute — selezione multipla, conferme, modale di dettaglio.
 *
 * `confirm()` nativo su ogni azione distruttiva (eliminazione singola e
 * bulk), come nel builder e nelle notifiche (`docs/UX-SPECIFICATION.md`
 * §3.4).
 *
 * La modale di dettaglio è costruita esclusivamente con le API del DOM
 * (`createElement`/`textContent`), mai `innerHTML` sui dati di una risposta:
 * quei valori provengono dalla submission di un visitatore del form, non
 * sono testo scritto dall'amministratore.
 */
window.LogicooFormEntries = window.LogicooFormEntries || {};

( function ( LFE, cfg ) {
	'use strict';

	function initSelectAll() {
		var selectAllBoxes = document.querySelectorAll( '[data-role="select-all"]' );

		selectAllBoxes.forEach( function ( source ) {
			source.addEventListener( 'change', function () {
				var checked = source.checked;

				document.querySelectorAll( '.logicoo-form-entries-table tbody input[type="checkbox"]' ).forEach( function ( cb ) {
					cb.checked = checked;
				} );

				selectAllBoxes.forEach( function ( other ) {
					other.checked = checked;
				} );
			} );
		} );
	}

	function initBulkDeleteButtons() {
		document.querySelectorAll( '[data-role="bulk-delete"]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				if ( ! window.confirm( cfg.bulkDeleteConfirm ) ) { // eslint-disable-line no-alert
					event.preventDefault();
				}
			} );
		} );
	}

	function confirmDelete( event ) {
		if ( ! window.confirm( cfg.deleteConfirm ) ) { // eslint-disable-line no-alert
			event.preventDefault();
		}
	}

	function initDeleteLinks() {
		document.querySelectorAll( '[data-role="delete-entry"]' ).forEach( function ( link ) {
			link.addEventListener( 'click', confirmDelete );
		} );
	}

	/**
	 * UR-XXX (docs/ARCHITECTURE.md §22.6): decide in base al **valore
	 * realmente salvato**, non al flag `strict_format_enabled` del campo —
	 * un campo non rigoroso il cui utente ha comunque digitato un URL
	 * completo ottiene comunque un link cliccabile. Solo `http`/`https`
	 * (mai `javascript:` o altri schemi), stesso principio di sicurezza già
	 * applicato server-side da `Validation\Rules\UrlFormatRule`.
	 *
	 * @param {string} value Valore grezzo del campo.
	 * @return {boolean}
	 */
	function isLikelyAbsoluteHttpUrl( value ) {
		try {
			var parsed = new URL( value );
			return 'http:' === parsed.protocol || 'https:' === parsed.protocol;
		} catch ( e ) {
			return false;
		}
	}

	/**
	 * @param {string} label Etichetta del campo (colonna `<th>`).
	 * @param {string} value Valore già formattato — per `type: 'signature'`, un URL di download protetto già costruito server-side (mai un valore di provenienza utente), stesso principio "solo API DOM, mai innerHTML" già in uso in questo file.
	 * @param {string} [type] Tipo di campo (`Database\EntryDataFormatter::build_detail_rows()`) — `'signature'` (SG-006) mostra un'anteprima immagine invece di testo puro, `'url'` (UR-XXX) mostra un link cliccabile quando il valore è un URL assoluto reale; qualunque altro valore (incluso assente) mantiene il comportamento originale.
	 * @param {Array<{name: string, url: string}>} [files] Link di download protetti già costruiti server-side (solo `type: 'file'`, uno per allegato — mai un percorso interno).
	 * @return {HTMLTableRowElement}
	 */
	function detailRow( label, value, type, files ) {
		var row = document.createElement( 'tr' );
		var th  = document.createElement( 'th' );
		var td  = document.createElement( 'td' );

		th.scope       = 'row';
		th.textContent = label;

		if ( 'signature' === type && value ) {
			var img = document.createElement( 'img' );
			img.src       = value;
			img.alt       = label;
			img.className = 'logicoo-form-entries-signature-preview';
			td.appendChild( img );
		} else if ( 'file' === type && files && files.length ) {
			files.forEach( function ( file, index ) {
				var fileLink = document.createElement( 'a' );
				fileLink.href        = file.url;
				fileLink.textContent = file.name;
				fileLink.rel         = 'noopener noreferrer';

				if ( index > 0 ) {
					td.appendChild( document.createTextNode( ', ' ) );
				}

				td.appendChild( fileLink );
			} );
		} else if ( 'url' === type && value && isLikelyAbsoluteHttpUrl( value ) ) {
			var link = document.createElement( 'a' );
			link.href        = value;
			link.textContent = value;
			link.target      = '_blank';
			link.rel         = 'noopener noreferrer';
			td.appendChild( link );
		} else {
			td.textContent = value;
		}

		row.appendChild( th );
		row.appendChild( td );

		return row;
	}

	/**
	 * Sezione della tabella con il suo titolo (RD-003) — un titolo di pagina prima
	 * delle righe dei campi che vi appartengono. Un campo senza pagina
	 * risolta (eliminato dal builder dopo la submission, mai perso
	 * silenziosamente) confluisce nel gruppo `cfg.otherFields`.
	 *
	 * EM-005: ogni sezione è un `<tbody>` e il titolo ne è l'intestazione (`scope="rowgroup"`): un `<th>` senza `scope`
	 * che occupa la riga intera è trattato da Chrome come intestazione di colonna, e NVDA leggeva tutti i titoli su ogni
	 * cella.
	 *
	 * @param {string} title       Titolo di pagina già risolto.
	 * @param {string} [className] Classe del titolo.
	 * @return {HTMLTableSectionElement}
	 */
	function groupSection( title, className ) {
		var section = document.createElement( 'tbody' );
		var row     = document.createElement( 'tr' );
		var th      = document.createElement( 'th' );

		th.colSpan     = 2;
		th.scope       = 'rowgroup';
		th.className   = className || 'logicoo-form-entries-modal-group';
		th.textContent = title;

		row.appendChild( th );
		section.appendChild( row );

		return section;
	}

	/**
	 * Elemento che aveva il fuoco all'apertura della modale (EM-003).
	 *
	 * @type {Element|null}
	 */
	var opener = null;

	/**
	 * EM-002: elementi raggiungibili con Tab dentro `root`, nell'ordine del documento; i sotto-alberi `hidden` sono
	 * esclusi.
	 *
	 * @param {Element} root Contenitore.
	 * @return {Element[]}
	 */
	function focusables( root ) {
		var list = [];

		( function walk( element ) {
			Array.prototype.forEach.call( element.children || [], function ( child ) {
				if ( child.hidden ) {
					return;
				}

				var tabindex = child.getAttribute( 'tabindex' );
				var native   = ( 'A' === child.tagName && child.hasAttribute( 'href' ) ) ||
					( /^(BUTTON|INPUT|SELECT|TEXTAREA)$/.test( child.tagName ) && ! child.disabled );

				if ( null !== tabindex ? Number( tabindex ) >= 0 : native ) {
					list.push( child );
				}

				walk( child );
			} );
		}( root ) );

		return list;
	}

	/**
	 * EM-002: dove va il fuoco premendo Tab (o Maiusc+Tab): dall'ultimo al primo, dal primo all'ultimo, e dentro la modale
	 * se il fuoco ne è fuori. `null` = il browser fa da sé.
	 *
	 * @param {Element[]} list      Elementi raggiungibili.
	 * @param {Element}   active    Elemento con il fuoco.
	 * @param {boolean}   backwards Maiusc premuto.
	 * @return {Element|null}
	 */
	function trapTarget( list, active, backwards ) {
		if ( ! list.length ) {
			return null;
		}

		var first = list[ 0 ];
		var last  = list[ list.length - 1 ];

		if ( -1 === list.indexOf( active ) ) {
			return backwards ? last : first;
		}

		if ( backwards ) {
			return active === first ? last : null;
		}

		return active === last ? first : null;
	}

	function onKeydown( event ) {
		if ( 'Escape' === event.key ) {
			closeModal();
			return;
		}

		var overlay = overlayEl();
		var dialog  = 'Tab' === event.key && overlay ? overlay.querySelector( '[role="dialog"]' ) : null;
		var target  = dialog ? trapTarget( focusables( dialog ), document.activeElement, event.shiftKey ) : null;

		if ( target ) {
			event.preventDefault();
			target.focus();
		}
	}

	function overlayEl() {
		return document.querySelector( '[data-role="entries-modal"]' );
	}

	function closeModal() {
		var overlay = overlayEl();

		if ( overlay ) {
			overlay.hidden = true;
		}

		document.removeEventListener( 'keydown', onKeydown, true );

		// EM-003: il fuoco torna dove era (pulsante "Details"), se c'è ancora; aprendo con un clic sulla riga era sul body.
		if ( opener && opener !== document.body && document.body.contains( opener ) && 'function' === typeof opener.focus ) {
			opener.focus();
		}

		opener = null;
	}

	function openModal( entry ) {
		var overlay = overlayEl();

		if ( ! overlay ) {
			return;
		}

		var title  = overlay.querySelector( 'h2' );
		var body   = overlay.querySelector( '[data-role="modal-body"]' );
		var footer = overlay.querySelector( '[data-role="modal-footer"]' );

		title.textContent = cfg.modalTitlePrefix + ' #' + entry.id;

		while ( body.firstChild ) {
			body.removeChild( body.firstChild );
		}

		while ( footer.firstChild ) {
			footer.removeChild( footer.firstChild );
		}

		var table = document.createElement( 'table' );
		table.className = 'logicoo-form-entries-modal-table';

		var section = document.createElement( 'tbody' );

		table.appendChild( section );
		section.appendChild( detailRow( cfg.reference, entry.reference ) );
		section.appendChild( detailRow( cfg.form, entry.form ) );
		section.appendChild( detailRow( cfg.date, entry.date ) );
		section.appendChild( detailRow( cfg.ip, entry.ip ) );

		if ( entry.fields && entry.fields.length ) {
			var currentGroup = null;
			var currentItem  = null;

			entry.fields.forEach( function ( field ) {
				var group = field.page || cfg.otherFields;
				var item  = field.item || null;

				if ( group !== currentGroup ) {
					currentGroup = group;
					currentItem  = null;
					section      = table.appendChild( groupSection( group ) );
				}

				// Una sezione per ripetizione di un gruppo (RP-015): titolo della riga, poi le etichette dei soli figli; i
				// campi della pagina dopo il gruppo tornano in una sezione della pagina, senza titolo ripetuto.
				if ( item !== currentItem ) {
					section = table.appendChild( item ? groupSection( item, 'logicoo-form-entries-modal-item' ) : document.createElement( 'tbody' ) );
				}

				currentItem = item;

				section.appendChild( detailRow( ( item && field.short_label ) || field.label || field.id, field.value, field.type, field.files ) );
			} );
		} else {
			var emptyRow  = document.createElement( 'tr' );
			var emptyCell = document.createElement( 'td' );

			emptyCell.colSpan     = 2;
			emptyCell.textContent = cfg.noFields;
			emptyRow.appendChild( emptyCell );
			section.appendChild( emptyRow );
		}

		body.appendChild( table );

		// PD-006: presente solo se questa risposta ha un PDF generato — URL sempre
		// costruito server-side da questo plugin (mai un valore di provenienza utente), stesso
		// principio "solo API DOM, mai innerHTML" già seguito per il resto di questo file.
		if ( entry.pdfUrl ) {
			var pdfLink = document.createElement( 'a' );
			pdfLink.href = entry.pdfUrl;
			pdfLink.className = 'button';
			pdfLink.textContent = cfg.downloadPdf;
			footer.appendChild( pdfLink );
		}

		// AZ-001: ZIP di tutti gli allegati, a sinistra di "Delete entry"; URL presente solo se ci sono allegati su
		// disco e il server ha l'estensione zip (AZ-002). Un normale link con nonce, nessuna richiesta AJAX (AZ-007).
		if ( entry.zipUrl ) {
			var zipLink = document.createElement( 'a' );
			zipLink.href = entry.zipUrl;
			zipLink.className = 'button';
			zipLink.textContent = cfg.downloadAttachments;
			footer.appendChild( zipLink );
		}

		var deleteLink = document.createElement( 'a' );
		deleteLink.href = entry.deleteUrl;
		deleteLink.className = 'button logicoo-form-entries-delete';
		deleteLink.textContent = cfg.delete;
		deleteLink.addEventListener( 'click', confirmDelete );

		var closeButton = document.createElement( 'button' );
		closeButton.type = 'button';
		closeButton.className = 'button button-primary';
		closeButton.textContent = cfg.closeModal;
		closeButton.addEventListener( 'click', closeModal );

		footer.appendChild( deleteLink );
		footer.appendChild( closeButton );

		opener         = overlay.hidden ? document.activeElement : opener;
		overlay.hidden = false;
		closeButton.focus();

		document.addEventListener( 'keydown', onKeydown, true );
	}

	function parseEntry( row ) {
		try {
			return JSON.parse( row.getAttribute( 'data-entry' ) );
		} catch ( error ) {
			return null;
		}
	}

	function initModalTriggers() {
		document.querySelectorAll( '.logicoo-form-entries-row' ).forEach( function ( row ) {
			row.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( 'input, a, button' ) ) {
					return;
				}

				var entry = parseEntry( row );

				if ( entry ) {
					openModal( entry );
				}
			} );

			var detailsButton = row.querySelector( '[data-role="view-details"]' );

			if ( detailsButton ) {
				detailsButton.addEventListener( 'click', function () {
					var entry = parseEntry( row );

					if ( entry ) {
						openModal( entry );
					}
				} );
			}
		} );

		var overlay = overlayEl();

		if ( ! overlay ) {
			return;
		}

		overlay.addEventListener( 'click', function ( event ) {
			if ( event.target === overlay ) {
				closeModal();
			}
		} );

		var closeIcon = overlay.querySelector( '[data-role="close-modal"]' );

		if ( closeIcon ) {
			closeIcon.addEventListener( 'click', closeModal );
		}
	}

	function init() {
		initSelectAll();
		initBulkDeleteButtons();
		initDeleteLinks();
		initModalTriggers();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	LFE.openModal  = openModal;
	LFE.closeModal = closeModal;
	LFE.focusables = focusables;
	LFE.trapTarget = trapTarget;
} )( window.LogicooFormEntries, window.LogicooFormEntriesData || {} );
