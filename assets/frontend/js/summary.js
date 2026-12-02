/**
 * Formulario frontend — riepilogo dal vivo dei campi compilati (RD-001) e
 * pagina di revisione prima dell'invio (RD-002).
 *
 * Enhancement JavaScript puro (nessun impatto sul percorso senza JS, stesso
 * principio già applicato a LF-005): se questo script non viene eseguito, né
 * il box né la pagina di revisione appaiono, e il form resta completo e
 * funzionante (`docs/SPECIFICATION.md` RD-001/RD-002).
 *
 * Costruzione letta interamente dal DOM già renderizzato (mai un nuovo JSON
 * incorporato): un solo passaggio sui `fieldConfigs` già usati da
 * `conditions.js`/`calculations.js`, leggendo etichetta/valore direttamente
 * dagli elementi visibili — evita di riaprire lo scoping minimo di sicurezza
 * già deciso per LF-005 (`docs/ARCHITECTURE.md` §12.4). RD-002 riusa
 * direttamente `readRows()`, nessuna seconda implementazione della lettura.
 *
 * Nessuna dipendenza da `LFF.Calculations`: il campo Totale è letto come
 * qualunque altro campo, dal suo `<output data-logicoo-form-total>` già
 * aggiornato da `calculations.js` nello stesso giro di `onFieldChange()` —
 * nessun doppio calcolo.
 *
 * **RD-002 — inserimento della pagina di revisione prima della cattura del
 * wizard**: la pagina virtuale va inserita in `.logicoo-form-pages` prima
 * che `form-core.js` catturi `this.pages` (`querySelectorAll` nel
 * costruttore di `Controller`) — garantito dall'ordine di enqueue
 * (`Frontend\Assets`: `summary` è dichiarato come dipendenza di `form-core`,
 * mai il contrario), non da un evento. Per questo `insertReviewPages()` gira
 * al livello più esterno di questo file (eseguito al caricamento dello
 * script), non dentro `LFF.Summary.init()` (che gira invece dentro
 * `Controller.init()`, quando `this.pages` è già stato catturato — troppo
 * tardi per la pagina di revisione, va bene per il box RD-001).
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF, data ) {
	'use strict';

	var i18n = ( data && data.i18n ) || {};

	/**
	 * Stessa trasformazione di `validation.js::fieldNameId()` — gli id di
	 * campo sono già vincolati server-side a `[a-zA-Z0-9_-]{1,64}`, nessun
	 * carattere speciale da escapare in un selettore `[name=...]`.
	 *
	 * @param {string} id Id di campo/sotto-campo.
	 * @return {string}
	 */
	function fieldNameId( id ) {
		return String( id || '' ).toLowerCase();
	}

	/**
	 * Etichetta visibile di un'opzione scelta (radio/checkbox), letta dal
	 * proprio `<label class="logicoo-form-choice-option">` — mai
	 * l'attributo `value` (che coincide con l'etichetta per costruzione, ma
	 * leggerlo dal DOM evita qualunque assunzione sulla forma dell'attributo).
	 *
	 * @param {HTMLInputElement} input Controllo radio/checkbox selezionato.
	 * @return {string}
	 */
	function choiceOptionLabel( input ) {
		var wrapper = input.closest( 'label.logicoo-form-choice-option' );

		return wrapper ? wrapper.textContent.trim() : input.value;
	}

	/**
	 * Valore visibile corrente di un campo (diverso da `Validation.getFieldValue()`:
	 * qui serve il **testo mostrato all'utente** — etichetta dell'opzione, non
	 * il valore HTML sottomesso — coerente con `docs/SPECIFICATION.md` RD-001,
	 * "mai il valore numerico LF-001"). `total`/`text2col`/`section`/`html`
	 * sono gestiti a parte dal chiamante, mai da questa funzione.
	 *
	 * @param {HTMLFormElement} form  Elemento form.
	 * @param {Object}          field Voce di configurazione (`id`/`type`).
	 * @return {string}
	 */
	function readDisplayValue( form, field ) {
		var name = 'field_' + fieldNameId( field.id );

		if ( 'file' === field.type ) {
			var fileInput = form.querySelector( '[name="' + name + '[]"]' );

			if ( ! fileInput || ! fileInput.files || ! fileInput.files.length ) {
				return '';
			}

			return Array.prototype.map.call( fileInput.files, function ( file ) {
				return file.name;
			} ).join( ', ' );
		}

		// Campo telefono con prefisso (LF-014): 2 controlli DOM distinti
		// (`field_{id}_prefix` + `field_{id}`), ma la stessa combinazione
		// "{prefisso} {numero}" che finisce realmente salvata — stesso
		// principio già applicato in `Submission\SubmissionRequest::value_for_field()`,
		// qui solo per la lettura dal vivo del riepilogo/pagina di revisione.
		if ( 'tel' === field.type ) {
			var numberEl = form.querySelector( '[name="' + name + '"]' );
			var number   = numberEl ? numberEl.value.trim() : '';

			if ( '' === number ) {
				return '';
			}

			var prefixEl = form.querySelector( '[name="' + name + '_prefix"]' );

			return prefixEl ? ( prefixEl.value.trim() + ' ' + number ).trim() : number;
		}

		// Campo Ora (LF-015): stesso principio di `tel` sopra, 2-3 controlli
		// DOM (`_hour`/`_minute`/`_period`) combinati in "HH:MM"/"HH:MM AM/PM".
		if ( 'time' === field.type ) {
			var hourEl = form.querySelector( '[name="' + name + '_hour"]' );
			var hour   = hourEl ? hourEl.value.trim() : '';

			if ( '' === hour ) {
				return '';
			}

			var minuteEl = form.querySelector( '[name="' + name + '_minute"]' );
			var minute   = minuteEl ? minuteEl.value.trim() : '0';
			var padded   = ( '0' + hour ).slice( -2 ) + ':' + ( '0' + minute ).slice( -2 );
			var periodEl = form.querySelector( '[name="' + name + '_period"]' );

			return periodEl ? padded + ' ' + periodEl.value.trim() : padded;
		}

		var arrayEls = form.querySelectorAll( '[name="' + name + '[]"]' );

		if ( arrayEls.length ) {
			var labels = [];

			arrayEls.forEach( function ( el ) {
				if ( 'checkbox' === el.type || 'radio' === el.type ) {
					if ( el.checked ) {
						labels.push( choiceOptionLabel( el ) );
					}
				} else if ( el.options && el.multiple ) {
					Array.prototype.forEach.call( el.selectedOptions || [], function ( option ) {
						labels.push( option.textContent.trim() );
					} );
				}
			} );

			return labels.join( ', ' );
		}

		var single = form.querySelector( '[name="' + name + '"]' );

		if ( ! single ) {
			return '';
		}

		if ( 'radio' === single.type ) {
			var checked = form.querySelector( '[name="' + name + '"]:checked' );

			return checked ? choiceOptionLabel( checked ) : '';
		}

		if ( 'SELECT' === single.tagName ) {
			if ( '' === single.value ) {
				return '';
			}

			var selectedOption = single.options[ single.selectedIndex ];

			return selectedOption ? selectedOption.textContent.trim() : '';
		}

		return single.value.trim();
	}

	/**
	 * Indice (0-based) in `controller.pages` della pagina reale che contiene
	 * `el` — usato dal pulsante "Modifica" di RD-002 per tornare alla pagina
	 * giusta (`controller.goTo()`); ignorato da RD-001, che non ne ha
	 * bisogno. `-1` se `el` non è dentro nessuna `.logicoo-form-page` nota
	 * (non dovrebbe mai accadere per un campo reale, difensivo).
	 *
	 * @param {Object}      controller Istanza `Controller`.
	 * @param {HTMLElement} el         Elemento da cui risalire.
	 * @return {number}
	 */
	function pageIndexOf( controller, el ) {
		var pageEl = el.closest( '.logicoo-form-page' );

		return pageEl ? controller.pages.indexOf( pageEl ) : -1;
	}

	/**
	 * Righe `{label, value, pageIndex}` del riepilogo — solo campi visibili
	 * (wrapper non `hidden`, popolato da `conditions.js`), non esclusi
	 * (`exclude`) e con un valore effettivamente inserito (un campo vuoto non
	 * produce alcuna riga: il box/la pagina di revisione mostrano "quanto è
	 * stato compilato finora", non un elenco esaustivo di tutti i campi del
	 * form). Riusata identicamente da RD-001 (box, `pageIndex` ignorato) e
	 * RD-002 (pagina di revisione, `pageIndex` guida il pulsante "Modifica").
	 *
	 * `data-summary-hide-quantity`/`data-summary-hide-total` escludono per intero i campi
	 * "Quantità"/"Totale" dal riepilogo, indipendentemente dal fatto che
	 * abbiano un valore — non un semplice "nascondi visivamente la riga":
	 * la riga non viene proprio prodotta, stesso trattamento già riservato a
	 * `section`/`html`/`exclude` qui sotto. "Totale quantità"
	 * (`total_quantity`) segue lo stesso `hideTotal` di "Totale
	 * valore/i" (non `hideQuantity`): è un valore calcolato di sola lettura
	 * come "Totale", non un campo Quantità editabile.
	 *
	 * @param {Object} controller Istanza `Controller` di `form-core.js`.
	 * @return {Array<{label: string, value: string, pageIndex: number}>}
	 */
	function readRows( controller ) {
		var rows = [];
		var form = controller.form;
		var root = controller.root;
		var hideQuantity = '1' === root.getAttribute( 'data-summary-hide-quantity' );
		var hideTotal = '1' === root.getAttribute( 'data-summary-hide-total' );

		controller.fieldConfigs.forEach( function ( field ) {
			var start = rows.length;

			readField( field );

			// RP-015: le righe di un campo di un gruppo portano la sezione (gruppo e titolo della riga).
			if ( field._lf_parent && rows.length > start ) {
				var section = sectionOf( root, field );

				for ( var i = start; i < rows.length; i++ ) {
					rows[ i ].section = section;
				}
			}
		} );

		return rows;

		function readField( field ) {
			// Il gruppo non ha un valore proprio: i suoi campi arrivano come campi virtuali, uno per riga.
			if ( 'section' === field.type || 'html' === field.type || 'hidden' === field.type || 'repeater' === field.type || field.exclude ) {
				return;
			}

			if ( ( 'quantity' === field.type && hideQuantity ) || ( ( 'total' === field.type || 'total_quantity' === field.type ) && hideTotal ) ) {
				return;
			}

			var wrapper = root.querySelector( '[data-logicoo-form-field="' + field.id + '"]' );

			if ( ! wrapper || wrapper.hidden ) {
				return;
			}

			var pageIndex = pageIndexOf( controller, wrapper );

			if ( 'text2col' === field.type ) {
				var subConfigs = Array.isArray( field.sub ) ? field.sub : [];

				wrapper.querySelectorAll( '.logicoo-form-field-subcolumn' ).forEach( function ( col, index ) {
					var subConfig = subConfigs[ index ];

					if ( subConfig && subConfig.exclude ) {
						return;
					}

					var subLabelEl = col.querySelector( '.logicoo-form-field-label' );
					var subInputEl = col.querySelector( 'input' );
					var subValue   = subInputEl ? subInputEl.value.trim() : '';

					if ( '' !== subValue ) {
						rows.push( { label: subLabelEl ? subLabelEl.textContent.trim() : '', value: subValue, pageIndex: pageIndex } );
					}
				} );

				return;
			}

			var labelEl = wrapper.querySelector( '.logicoo-form-field-label' );
			var label   = labelEl ? labelEl.textContent.trim() : '';

			if ( 'total' === field.type || 'total_quantity' === field.type ) {
				var totalAttr = 'total' === field.type ? 'data-logicoo-form-total' : 'data-logicoo-form-total-quantity';
				var totalEl   = wrapper.querySelector( '[' + totalAttr + ']' );

				rows.push( { label: label, value: totalEl ? totalEl.textContent.trim() : '', pageIndex: pageIndex } );

				return;
			}

			var value = readDisplayValue( form, field );

			if ( '' !== value ) {
				rows.push( { label: label, value: value, pageIndex: pageIndex } );
			}
		}
	}

	/**
	 * Sezione di un campo virtuale di un gruppo (RP-015): etichetta del gruppo e titolo attuale della riga (con `{n}` e i
	 * valori già sostituiti da `repeater.js`). `key` distingue le righe.
	 *
	 * @param {HTMLElement} root  Contenitore `.logicoo-form`.
	 * @param {Object}      field Configurazione del campo virtuale (`_lf_parent`, `_lf_row`).
	 * @return {{key: string, group: string, title: string}}
	 */
	function sectionOf( root, field ) {
		var groupLabelEl = root.querySelector( '[data-logicoo-form-field="' + field._lf_parent + '"] .logicoo-form-field-label' );
		var wrapper      = root.querySelector( '[data-logicoo-form-field="' + field.id + '"]' );
		var rowEl        = wrapper ? wrapper.closest( '[data-lf-row]' ) : null;
		var titleEl      = rowEl ? rowEl.querySelector( '[data-lf-row-title]' ) : null;

		return {
			key: field._lf_parent + ':' + ( rowEl ? rowEl.getAttribute( 'data-lf-row' ) : '' ),
			group: groupLabelEl ? groupLabelEl.textContent.trim() : '',
			title: titleEl ? titleEl.textContent.trim() : ''
		};
	}

	/**
	 * Riga di intestazione di una sezione (RP-015) prima del primo campo di una riga di un gruppo: `dt` = gruppo,
	 * `dd` = titolo della riga. `null` se il campo non apre una sezione nuova.
	 *
	 * @param {Object}      row       Riga del riepilogo.
	 * @param {Object|null} previous  Riga precedente.
	 * @param {string}      className Classe della riga (`…-summary-row` o `…-review-row`).
	 * @return {HTMLElement|null}
	 */
	function sectionHeading( row, previous, className ) {
		if ( ! row.section || ( previous && previous.section && previous.section.key === row.section.key ) ) {
			return null;
		}

		var rowEl = document.createElement( 'div' );
		rowEl.className = className + ' ' + className + '--item';

		var dt = document.createElement( 'dt' );
		dt.textContent = row.section.group;

		var dd = document.createElement( 'dd' );
		dd.textContent = row.section.title;

		rowEl.appendChild( dt );
		rowEl.appendChild( dd );

		return rowEl;
	}

	/*
	 * Contatore per gli id dei titoli: più form con il riepilogo nella stessa
	 * pagina (PF-002).
	 */
	var titleCount = 0;

	/**
	 * Il riquadro è una `<section>` con il nome dato dal suo titolo
	 * (`aria-labelledby`): un landmark "region", ammesso dentro il `main` del
	 * tema, a differenza di un `<aside>` (PF-002). Niente `aria-live`: una
	 * regione live faceva rileggere l'intero riepilogo a ogni modifica di un
	 * campo (PF-001); Totale, Totale quantità e gruppi ripetibili hanno i
	 * propri annunci. Titolo `<h2>`, come quelli del form e delle pagine, per
	 * non saltare livelli (PF-003, docs/ARCHITECTURE.md §33.1).
	 *
	 * @param {boolean} sidebar Se il box va posizionato come colonna laterale (RD-001, posizione configurabile per formulario).
	 * @return {HTMLElement}
	 */
	function buildSummaryElement( sidebar ) {
		var section = document.createElement( 'section' );
		var titleId = 'logicoo-form-summary-title-' + ( ++titleCount );

		section.className = 'logicoo-form-summary' + ( sidebar ? ' logicoo-form-summary--sidebar' : '' );
		section.setAttribute( 'data-logicoo-form-summary', '' );
		section.setAttribute( 'aria-labelledby', titleId );

		var heading = document.createElement( 'h2' );
		heading.className = 'logicoo-form-summary-title';
		heading.id = titleId;
		heading.textContent = i18n.summaryTitle || 'Summary';

		var empty = document.createElement( 'p' );
		empty.className = 'logicoo-form-summary-empty';
		empty.textContent = i18n.summaryEmpty || 'Filled-in fields will appear here.';

		var list = document.createElement( 'dl' );
		list.className = 'logicoo-form-summary-list';
		list.hidden = true;

		section.appendChild( heading );
		section.appendChild( empty );
		section.appendChild( list );

		return section;
	}

	/**
	 * @param {Object}                                  controller Istanza `Controller`.
	 * @param {Array<{label: string, value: string}>} rows       Righe da mostrare.
	 * @return {void}
	 */
	function render( controller, rows ) {
		var summaryEl = controller.summaryEl;

		if ( ! summaryEl ) {
			return;
		}

		var listEl  = summaryEl.querySelector( '.logicoo-form-summary-list' );
		var emptyEl = summaryEl.querySelector( '.logicoo-form-summary-empty' );

		listEl.textContent = '';

		if ( 0 === rows.length ) {
			listEl.hidden = true;
			emptyEl.hidden = false;

			return;
		}

		listEl.hidden = false;
		emptyEl.hidden = true;

		rows.forEach( function ( row, index ) {
			var heading = sectionHeading( row, rows[ index - 1 ] || null, 'logicoo-form-summary-row' );

			if ( heading ) {
				listEl.appendChild( heading );
			}

			var rowEl = document.createElement( 'div' );
			rowEl.className = 'logicoo-form-summary-row';

			var dt = document.createElement( 'dt' );
			dt.textContent = row.label;

			var dd = document.createElement( 'dd' );
			dd.textContent = row.value;

			rowEl.appendChild( dt );
			rowEl.appendChild( dd );
			listEl.appendChild( rowEl );
		} );
	}

	/**
	 * Punto di ancoraggio dello shortcode `[logicoo_form_summary]` (posizione
	 * "Con shortcode"): prima quello dedicato a questo formulario
	 * (`id="X"`), poi il primo senza `id` non ancora occupato. `null` se la
	 * pagina non ne contiene: il riepilogo ricade "In linea".
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {HTMLElement|null}
	 */
	function findSlot( rootEl ) {
		var formId = rootEl.getAttribute( 'data-form-id' );
		var slots  = Array.prototype.slice.call( document.querySelectorAll( '.logicoo-form-summary-slot' ) );

		function pick( slotFormId ) {
			return slots.filter( function ( slot ) {
				return ! slot.firstChild && slot.getAttribute( 'data-logicoo-form-summary-for' ) === slotFormId;
			} )[ 0 ] || null;
		}

		return pick( formId ) || pick( '' );
	}

	/**
	 * Costruisce e inserisce il box nel DOM se il riepilogo è attivo per
	 * questo formulario — chiamato una sola volta da `Controller.init()`.
	 *
	 * **Posizionamento** (`docs/ARCHITECTURE.md` §12.4): "In linea" (default)
	 * inserisce il box subito prima della barra di navigazione finale, nel
	 * flusso normale del form; "Colonna laterale" lo inserisce come primo
	 * figlio del form e lo affianca al resto del contenuto con un semplice
	 * `float` CSS (nessuna nuova griglia, stessa soglia responsive di
	 * 640px del resto del foglio di stile — sotto quella soglia il float si disattiva e
	 * il box degrada automaticamente a "In linea" in cima al form).
	 *
	 * Localizza anche la pagina di revisione (RD-002, se `insertReviewPages()`
	 * l'ha già inserita nel DOM prima che `form-core.js` catturasse
	 * `this.pages`) — le 2 funzionalità sono indipendenti tra loro (un
	 * formulario può avere l'una senza l'altra), entrambe gestite qui perché
	 * `Controller.init()` è l'unico aggancio disponibile per entrambe.
	 *
	 * @param {Object} controller Istanza `Controller` di `form-core.js`.
	 * @return {void}
	 */
	function init( controller ) {
		controller.reviewPageEl = controller.root.querySelector( '.logicoo-form-page--review' );

		if ( '1' !== controller.root.getAttribute( 'data-summary-enabled' ) ) {
			return;
		}

		var position  = controller.root.getAttribute( 'data-summary-position' );
		var sidebar   = 'sidebar' === position;
		var summaryEl = buildSummaryElement( sidebar );
		var slot      = 'shortcode' === position ? findSlot( controller.root ) : null;

		if ( slot ) {
			// ML-012 (M4b) — form ripreso in un'altra lingua (`lang` sul contenitore): il riepilogo, fuori dal form, la segue.
			if ( controller.root.hasAttribute( 'lang' ) ) {
				slot.setAttribute( 'lang', controller.root.getAttribute( 'lang' ) );
			}

			slot.appendChild( summaryEl );
		} else if ( sidebar ) {
			controller.form.insertBefore( summaryEl, controller.form.firstChild );
		} else if ( controller.navEl ) {
			controller.navEl.parentNode.insertBefore( summaryEl, controller.navEl );
		} else {
			controller.form.appendChild( summaryEl );
		}

		controller.summaryEl = summaryEl;

		apply( controller );
	}

	/**
	 * Ricalcola e ridisegna il riepilogo — chiamato da `Controller.onFieldChange()`
	 * ad ogni `input`/`change`, dopo `applyConditions()`/`applyCalculations()`
	 * (stesso giro di lettura DOM, nessuna lettura duplicata).
	 *
	 * @param {Object} controller Istanza `Controller` di `form-core.js`.
	 * @return {void}
	 */
	function apply( controller ) {
		if ( ! controller.summaryEl ) {
			return;
		}

		render( controller, readRows( controller ) );
	}

	/**
	 * Markup vuoto della pagina di revisione (RD-002) — contenuto reale
	 * generato solo all'ingresso nella pagina, mai qui (vedi `renderReview()`).
	 *
	 * @return {HTMLElement}
	 */
	function buildReviewElement() {
		var section = document.createElement( 'section' );
		section.className = 'logicoo-form-page logicoo-form-page--review';
		section.setAttribute( 'data-logicoo-form-page', '' );

		var heading = document.createElement( 'h2' );
		heading.className = 'logicoo-form-page-title';
		heading.textContent = i18n.reviewTitle || 'Review your answers';

		var list = document.createElement( 'dl' );
		list.className = 'logicoo-form-review-list';

		section.appendChild( heading );
		section.appendChild( list );

		return section;
	}

	/**
	 * Ricostruisce il contenuto della pagina di revisione — chiamata solo
	 * quando il wizard vi entra effettivamente (`onPageChange()`), non ad
	 * ogni `input`/`change` come RD-001 (`docs/ARCHITECTURE.md` §12.5: la
	 * navigazione tra pagine è un evento raro rispetto alla digitazione).
	 * Ogni riga con un `pageIndex` noto guadagna un pulsante "Modifica" che
	 * richiama `controller.goTo( pageIndex )` — nessun dato nuovo raccolto o
	 * inviato, solo navigazione tra pagine già esistenti del wizard.
	 *
	 * @param {Object} controller Istanza `Controller` di `form-core.js`.
	 * @return {void}
	 */
	function renderReview( controller ) {
		var reviewEl = controller.reviewPageEl;

		if ( ! reviewEl ) {
			return;
		}

		var list = reviewEl.querySelector( '.logicoo-form-review-list' );

		list.textContent = '';

		var rows = readRows( controller );

		if ( 0 === rows.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'logicoo-form-review-empty';
			empty.textContent = i18n.summaryEmpty || 'Filled-in fields will appear here.';
			list.appendChild( empty );

			return;
		}

		rows.forEach( function ( row, index ) {
			var heading = sectionHeading( row, rows[ index - 1 ] || null, 'logicoo-form-review-row' );

			if ( heading ) {
				list.appendChild( heading );
			}

			var rowEl = document.createElement( 'div' );
			rowEl.className = 'logicoo-form-review-row';

			var dt = document.createElement( 'dt' );
			dt.textContent = row.label;

			var dd = document.createElement( 'dd' );

			var valueEl = document.createElement( 'span' );
			valueEl.className = 'logicoo-form-review-value';
			valueEl.textContent = row.value;
			dd.appendChild( valueEl );

			if ( row.pageIndex > -1 ) {
				var editBtn = document.createElement( 'button' );
				editBtn.type = 'button';
				editBtn.className = 'logicoo-form-review-edit';
				editBtn.textContent = i18n.reviewEdit || 'Edit';
				editBtn.addEventListener( 'click', function () {
					controller.goTo( row.pageIndex );
				} );
				dd.appendChild( editBtn );
			}

			rowEl.appendChild( dt );
			rowEl.appendChild( dd );
			list.appendChild( rowEl );
		} );
	}

	/**
	 * Chiamata da `Controller.goTo()` ad ogni cambio pagina (RD-002): se la
	 * pagina appena mostrata è la pagina di revisione, ne ricostruisce il
	 * contenuto. Nessun effetto per un formulario senza pagina di revisione
	 * (`controller.reviewPageEl` mai popolato da `init()` in quel caso).
	 *
	 * **Box RD-001 nascosto sulla pagina di revisione**: quando entrambe le
	 * funzionalità sono attive sullo stesso formulario, il box (fuori da
	 * `.logicoo-form-pages`, §12.4) duplicherebbe le etichette/valori già
	 * mostrati dalla pagina di revisione. Ricalcolato ad ogni cambio pagina
	 * (entrare **e uscire** dalla revisione, es. col pulsante "Modifica" o
	 * "Indietro"), non solo all'ingresso: nessun nuovo stato da tracciare,
	 * la visibilità dipende solo dalla pagina corrente.
	 *
	 * @param {Object} controller Istanza `Controller` di `form-core.js`.
	 * @return {void}
	 */
	function onPageChange( controller ) {
		if ( controller.summaryEl ) {
			controller.summaryEl.hidden = controller.pages[ controller.currentPageIndex ] === controller.reviewPageEl;
		}

		if ( ! controller.reviewPageEl ) {
			return;
		}

		if ( controller.pages[ controller.currentPageIndex ] === controller.reviewPageEl ) {
			renderReview( controller );
		}
	}

	/**
	 * Inserisce la pagina di revisione (vuota) in `.logicoo-form-pages` per
	 * ogni formulario idoneo — `data-review-enabled="1"` **e** più di una
	 * pagina reale (`data-pages`, emesso da `Frontend\FormRenderer` prima che
	 * questo script giri: un formulario a pagina singola è già interamente
	 * visibile prima dell'invio, `docs/ARCHITECTURE.md` §12.5). Eseguita al
	 * livello più esterno di questo file — vedi nota in cima al file sul
	 * perché non può aspettare `Controller.init()`.
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function maybeInsertReviewPage( rootEl ) {
		if ( '1' !== rootEl.getAttribute( 'data-review-enabled' ) ) {
			return;
		}

		if ( ! ( parseInt( rootEl.getAttribute( 'data-pages' ), 10 ) > 1 ) ) {
			return;
		}

		var pagesContainer = rootEl.querySelector( '.logicoo-form-pages' );

		if ( ! pagesContainer ) {
			return;
		}

		pagesContainer.appendChild( buildReviewElement() );
	}

	function insertReviewPages() {
		document.querySelectorAll( '[data-logicoo-form]' ).forEach( maybeInsertReviewPage );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', insertReviewPages );
	} else {
		insertReviewPages();
	}

	LFF.Summary = {
		init: init,
		apply: apply,
		onPageChange: onPageChange
	};
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
