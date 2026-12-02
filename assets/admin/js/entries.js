/**
 * Risposte ricevute — selezione multipla, conferme, modale di dettaglio, ricerca in tempo reale (ES-005) e
 * tendina dei form ristretta alla categoria (FC-006).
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

	/**
	 * Gestori delegati sul documento (docs/ARCHITECTURE.md §53.5): tabella, pulsanti e caselle "Select all" vengono
	 * sostituiti dall'aggiornamento in tempo reale, quindi nessun gestore resta legato a un elemento della lista.
	 *
	 * @param {Event} event Clic.
	 */
	function onDocumentClick( event ) {
		var target = event.target;

		if ( ! target || 'function' !== typeof target.closest ) {
			return;
		}

		if ( target.closest( '[data-role="bulk-delete"]' ) ) {
			if ( ! window.confirm( cfg.bulkDeleteConfirm ) ) { // eslint-disable-line no-alert
				event.preventDefault();
			}

			return;
		}

		// BK-032 — annullamento in blocco: i posti tornano liberi, quindi si chiede conferma come per l'eliminazione.
		if ( target.closest( '[data-role="bulk-cancel"]' ) ) {
			if ( ! window.confirm( cfg.bulkCancelConfirm ) ) { // eslint-disable-line no-alert
				event.preventDefault();
			}

			return;
		}

		if ( target.closest( '[data-role="delete-entry"]' ) ) {
			confirmDelete( event );
			return;
		}

		var row = target.closest( '.logicoo-form-entries-row' );

		// Clic sulla riga (fuori da controlli) o sul pulsante "Details".
		if ( ! row || ( target.closest( 'input, a, button' ) && ! target.closest( '[data-role="view-details"]' ) ) ) {
			return;
		}

		var entry = parseEntry( row );

		if ( entry ) {
			openModal( entry );
		}
	}

	/**
	 * @param {Event} event Cambio di un controllo.
	 */
	function onDocumentChange( event ) {
		var target = event.target;

		if ( ! target || 'function' !== typeof target.closest ) {
			return;
		}

		if ( target.closest( '[data-role="select-all"]' ) ) {
			var checked = target.checked;

			document.querySelectorAll( '.logicoo-form-entries-table tbody input[type="checkbox"], [data-role="select-all"]' ).forEach( function ( cb ) {
				cb.checked = checked;
			} );

			return;
		}

		if ( target.closest( '[data-role="entries-category"]' ) ) {
			narrowForms( target.value );
		}
	}

	function confirmDelete( event ) {
		if ( ! window.confirm( cfg.deleteConfirm ) ) { // eslint-disable-line no-alert
			event.preventDefault();
		}
	}

	/**
	 * FC-006 (docs/ARCHITECTURE.md §54.3): la tendina dei form mostra solo quelli della categoria scelta; gli altri
	 * sono nascosti e disattivati, così i lettori di schermo non li elencano. Un form scelto che esce dalla categoria
	 * torna a "All forms".
	 *
	 * @param {string} category Valore della tendina delle categorie (`''` = tutte, id oppure `none`).
	 */
	function narrowForms( category ) {
		var select = document.querySelector( '[data-role="entries-form"]' );

		if ( ! select ) {
			return;
		}

		Array.prototype.forEach.call( select.options, function ( option ) {
			var own = option.getAttribute( 'data-lf-category' );

			if ( null === own ) {
				return;
			}

			var hide = '' !== category && own !== category;

			option.hidden   = hide;
			option.disabled = hide;

			if ( hide && option.selected ) {
				select.value = '0';
			}
		} );
	}

	/**
	 * ES-005: attesa dopo l'ultimo tasto, prima di chiedere la lista.
	 *
	 * @type {number}
	 */
	var SEARCH_DELAY = 300;

	/**
	 * Stato dell'aggiornamento in tempo reale: vale solo l'ultima risposta (`sequence`), la precedente è annullata.
	 */
	var live = {
		timer: null,
		controller: null,
		sequence: 0,
		last: null,
	};

	/**
	 * Parametri della richiesta: tutti i campi del form dei filtri, più azione e nonce; la pagina non c'è, quindi un
	 * termine nuovo riparte dalla pagina 1.
	 *
	 * @param {HTMLFormElement} form Form dei filtri.
	 * @return {URLSearchParams}
	 */
	function listParams( form ) {
		var params = new window.URLSearchParams();

		new window.FormData( form ).forEach( function ( value, name ) {
			if ( 'string' === typeof value ) {
				params.append( name, value );
			}
		} );

		params.set( 'action', cfg.listAction );
		params.set( 'nonce', cfg.listNonce );

		return params;
	}

	/**
	 * Applica la risposta dell'endpoint: risultati (markup stampato dal server con lo stesso metodo della pagina, già
	 * escapato, mai dati costruiti qui), annuncio una volta per risposta (ES-009) e URL (`history.replaceState`).
	 * Il fuoco resta dov'è: il campo di ricerca sta fuori dai risultati.
	 *
	 * @param {{html: string, total: number, announce: string, url: string}} data    Risposta.
	 * @param {Element}                                                      results Contenitore dei risultati.
	 * @param {Element|null}                                                 status  Regione `aria-live`.
	 */
	function applyList( data, results, status ) {
		results.innerHTML = String( data.html || '' );

		if ( status ) {
			// Stesso testo di prima: uno spazio unificatore lo rende diverso, così viene annunciato di nuovo.
			status.textContent = status.textContent === data.announce ? data.announce + '\u00a0' : data.announce;
		}

		if ( data.url && window.history && 'function' === typeof window.history.replaceState ) {
			window.history.replaceState( null, '', data.url );
		}
	}

	/**
	 * Chiede la lista per i filtri del form, annullando la richiesta precedente.
	 *
	 * @param {HTMLFormElement} form    Form dei filtri.
	 * @param {Element}         results Contenitore dei risultati.
	 * @param {Element|null}    status  Regione `aria-live`.
	 * @return {Promise}
	 */
	function refreshList( form, results, status ) {
		var sequence = ++live.sequence;

		if ( live.controller ) {
			live.controller.abort();
		}

		live.controller = 'function' === typeof window.AbortController ? new window.AbortController() : null;

		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: listParams( form ),
			signal: live.controller ? live.controller.signal : undefined,
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( sequence === live.sequence && json && json.success && json.data ) {
				applyList( json.data, results, status );
			}
		} ).catch( function () {
			// Annullata o non riuscita: la lista resta quella di prima, e "Filter" funziona sempre.
		} );
	}

	/**
	 * ES-005: la lista segue il campo di ricerca senza ricaricare la pagina. Senza `fetch` o senza i dati del server
	 * resta il form GET (ES-006).
	 */
	function initLiveSearch() {
		var input   = document.querySelector( '[data-role="entries-search"]' );
		var results = document.querySelector( '[data-role="entries-results"]' );
		var status  = document.querySelector( '[data-role="entries-status"]' );

		if ( ! input || ! input.form || ! results || ! cfg.ajaxUrl || ! cfg.listNonce || 'function' !== typeof window.fetch || 'function' !== typeof window.FormData ) {
			return;
		}

		live.last = input.value.trim();

		input.addEventListener( 'input', function () {
			window.clearTimeout( live.timer );

			live.timer = window.setTimeout( function () {
				var value = input.value.trim();

				if ( value === live.last ) {
					return;
				}

				live.last = value;
				refreshList( input.form, results, status );
			}, SEARCH_DELAY );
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
	 * @param {string} [url] Solo `type: 'addon_link'` (UR-C6): indirizzo dello stesso host già controllato server-side.
	 * @return {HTMLTableRowElement}
	 */
	function detailRow( label, value, type, files, url ) {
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
		} else if ( 'addon_link' === type && url && /^https?:\/\//i.test( url ) ) {
			// UR-C6: riga di un addon con un link dell'amministrazione, nella stessa scheda; il testo resta testo.
			var addonLink = document.createElement( 'a' );
			addonLink.href        = url;
			addonLink.textContent = value;
			td.appendChild( addonLink );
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

	/**
	 * Riga della lista di una risposta.
	 *
	 * @param {number} id Id della risposta.
	 * @return {?Element}
	 */
	function rowOf( id ) {
		var rows = document.querySelectorAll( '.logicoo-form-entries-row' );

		for ( var i = 0; i < rows.length; i++ ) {
			var entry = parseEntry( rows[ i ] );

			if ( entry && entry.id === id ) {
				return rows[ i ];
			}
		}

		return null;
	}

	/**
	 * BK-032 — blocco dello stato in testa al dettaglio: stato, pulsanti, messaggio dell'ultima azione, storico.
	 * Solo API DOM e `textContent`.
	 *
	 * @param {Object} entry Dati della risposta, con `status`.
	 * @return {Element}
	 */
	function statusBlock( entry ) {
		var block = document.createElement( 'div' );
		var line  = document.createElement( 'p' );
		var label = document.createElement( 'strong' );

		block.className = 'logicoo-form-entries-status';
		label.textContent = cfg.status + ': ';
		line.appendChild( label );
		line.appendChild( document.createTextNode( entry.status.label ) );
		block.appendChild( line );

		var group = document.createElement( 'div' );

		group.setAttribute( 'role', 'group' );
		group.setAttribute( 'aria-label', cfg.statusActions );
		group.className = 'logicoo-form-entries-status-actions';

		( entry.status.actions || [] ).forEach( function ( item ) {
			var button = document.createElement( 'button' );

			button.type = 'button';
			button.className = 'button';
			button.textContent = item.label;
			button.setAttribute( 'data-status-action', item.action );
			button.addEventListener( 'click', function () {
				changeStatus( entry, item.action, block );
			} );
			group.appendChild( button );
		} );

		block.appendChild( group );

		var message = document.createElement( 'p' );

		message.className = 'logicoo-form-entries-status-message';
		message.setAttribute( 'data-role', 'status-message' );
		message.tabIndex = -1;
		message.hidden = true;
		block.appendChild( message );

		if ( entry.status.history && entry.status.history.length ) {
			var title = document.createElement( 'h3' );
			var list  = document.createElement( 'ul' );

			title.textContent = cfg.statusHistory;
			entry.status.history.forEach( function ( text ) {
				var item = document.createElement( 'li' );

				item.textContent = text;
				list.appendChild( item );
			} );
			block.appendChild( title );
			block.appendChild( list );
		}

		return block;
	}

	/**
	 * Mostra un messaggio nel blocco dello stato e gli dà il fuoco, così il lettore di schermo lo legge.
	 *
	 * @param {Element} block Blocco dello stato.
	 * @param {string}  text  Messaggio.
	 * @param {boolean} error Messaggio d'errore.
	 */
	function showStatusMessage( block, text, error ) {
		var message = block.querySelector( '[data-role="status-message"]' );

		if ( ! message ) {
			return;
		}

		message.textContent = text;
		message.hidden = false;
		message.classList.toggle( 'is-error', !! error );
		message.focus();
	}

	/**
	 * Cambio di stato dal dettaglio (AJAX con nonce): aggiorna la riga e il dettaglio, poi annuncia l'esito.
	 *
	 * @param {Object}  entry  Dati della risposta.
	 * @param {string}  action `confirm`, `cancel` o `restore`.
	 * @param {Element} block  Blocco dello stato.
	 */
	function changeStatus( entry, action, block ) {
		if ( 'cancel' === action && ! window.confirm( cfg.statusCancelConfirm ) ) { // eslint-disable-line no-alert
			return;
		}

		var buttons = block.querySelectorAll( '[data-status-action]' );
		var body    = new window.FormData();

		Array.prototype.forEach.call( buttons, function ( button ) {
			button.disabled = true;
		} );

		body.append( 'action', cfg.statusAction );
		body.append( 'nonce', cfg.statusNonce );
		body.append( 'entry', String( entry.id ) );
		body.append( 'status_action', action );

		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( json && json.data && json.data.message ? json.data.message : cfg.statusError );
			}

			entry.status = json.data.status;

			var row = rowOf( entry.id );

			if ( row ) {
				row.setAttribute( 'data-entry', JSON.stringify( entry ) );

				var cell = row.querySelector( '[data-role="entry-status"]' );

				if ( cell && entry.status ) {
					cell.textContent = entry.status.label;
				}
			}

			openModal( entry );

			var fresh = overlayEl().querySelector( '.logicoo-form-entries-status' );

			if ( fresh ) {
				showStatusMessage( fresh, json.data.message, false );
			}
		} ).catch( function ( error ) {
			Array.prototype.forEach.call( buttons, function ( button ) {
				button.disabled = false;
			} );
			showStatusMessage( block, error && error.message ? error.message : cfg.statusError, true );
		} );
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

	/**
	 * @param {Object}       entry    Dati della risposta (`data-entry`).
	 * @param {Element=}     returnTo Dove riportare il fuoco alla chiusura (EL-002); senza, l'elemento che ha il fuoco.
	 */
	function openModal( entry, returnTo ) {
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

		if ( entry.status ) {
			body.appendChild( statusBlock( entry ) );
		}

		var table = document.createElement( 'table' );
		table.className = 'logicoo-form-entries-modal-table';

		var section = document.createElement( 'tbody' );

		table.appendChild( section );
		section.appendChild( detailRow( cfg.reference, entry.reference ) );
		section.appendChild( detailRow( cfg.form, entry.form ) );
		section.appendChild( detailRow( cfg.date, entry.date ) );
		section.appendChild( detailRow( cfg.ip, entry.ip ) );

		// ML-004 — lingua della risposta, solo quando il server la manda.
		if ( entry.language ) {
			section.appendChild( detailRow( cfg.language, entry.language ) );
		}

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

				section.appendChild( detailRow( ( item && field.short_label ) || field.label || field.id, field.value, field.type, field.files, field.url ) );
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

		if ( overlay.hidden ) {
			opener = returnTo || document.activeElement;
		}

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

	function initModal() {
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

	/**
	 * EL-002 — pagina aperta dal link di una risposta: il server segna la sua riga con `data-lf-open`. La modale si apre
	 * subito e alla chiusura il fuoco va sul suo "Details", senza passarci prima (un fuoco in più farebbe leggere a NVDA
	 * il pulsante e poi la finestra, EL-009).
	 */
	function openRequested() {
		var row   = document.querySelector( '[data-lf-open="1"]' );
		var entry = row ? parseEntry( row ) : null;

		if ( entry ) {
			openModal( entry, row.querySelector( '[data-role="view-details"]' ) );
		}
	}

	function init() {
		document.addEventListener( 'click', onDocumentClick );
		document.addEventListener( 'change', onDocumentChange );
		initModal();
		initLiveSearch();
		openRequested();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	LFE.openModal   = openModal;
	LFE.closeModal  = closeModal;
	LFE.openRequested = openRequested;
	LFE.focusables  = focusables;
	LFE.trapTarget  = trapTarget;
	LFE.narrowForms = narrowForms;
	LFE.applyList   = applyList;
	LFE.refreshList = refreshList;
	LFE.changeStatus = changeStatus;
} )( window.LogicooFormEntries, window.LogicooFormEntriesData || {} );
