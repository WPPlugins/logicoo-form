/**
 * Formulario frontend — widget combobox per il campo Selezione, con ricerca
 * come prima voce dentro il popup. Un widget scritto da zero, perché un
 * `<select>` nativo apre un popup gestito dal browser/sistema operativo,
 * impossibile da riempire con HTML proprio (per esempio un campo di
 * ricerca).
 *
 * **Architettura**: il `<select>` nativo resta l'unica fonte di verità per
 * submission/validazione — mai rimosso dal DOM, solo reso invisibile
 * (`opacity: 0`, sovrapposto esattamente al pulsante visibile via
 * `position: absolute` nello stesso contenitore) e "sordo" al mouse
 * (`pointer-events: none`, il widget sopra intercetta tutti i click).
 * Questo, non uno pseudo-elemento decorativo, è il motivo per cui il
 * `<select>` resta dimensionalmente identico al pulsante: `reportValidity()`
 * ancora il proprio popup nativo alla posizione dell'elemento chiamante, e
 * un elemento `display: none`/`hidden` non avrebbe una posizione da cui
 * ancorarlo — un campo obbligatorio lasciato vuoto perderebbe silenziosamente
 * il proprio avviso nativo. Stesso principio già in uso in questo progetto
 * per l'overlay trasparente del campo Allegati (`FileField`/`file-upload.js`),
 * qui applicato al ruolo opposto (il controllo nativo sta *sotto*, non sopra,
 * perché qui è il widget sopra a dover intercettare i click, non il nativo).
 *
 * Ogni interazione del widget (scelta di un'opzione, click su un'opzione
 * filtrata da tastiera) muta direttamente il `<select>` nativo
 * (`select.value` in modalità singola, `option.selected` in modalità
 * multipla) e dispatcha `input`+`change` con `bubbles: true` — stesso
 * pattern già in uso in questo progetto per una mutazione programmatica di
 * un controllo nativo (`quantity-stepper.js`). Nessun'altra parte del
 * frontend (`conditions.js`, `calculations.js`, `summary.js`,
 * `validation.js::collectValues()`) necessita di alcuna modifica: leggono
 * tutte `select.value`/`select.selectedOptions` con le API DOM standard,
 * indistinguibili da una scelta fatta nel `<select>` nativo stesso.
 *
 * **Nessun `innerHTML` sui dati**: le voci del listbox sono costruite da
 * `document.createElement`/`textContent` a partire dalle `<option>` già
 * presenti nel markup (già escapate server-side da `SelectField::render()`),
 * mai da una ricostruzione HTML.
 *
 * **Tastiera/ARIA** (pattern "listbox popup" delle WAI-ARIA Authoring
 * Practices, variante con l'input di ricerca come primo elemento del popup
 * invece che nel pulsante innescante): il pulsante innescante ha
 * `aria-haspopup="listbox"`/`aria-expanded`; il popup contiene un
 * `role="searchbox"` (non `role="combobox"` sul pulsante: qui il testo
 * digitato non è mai il valore scelto, resta un filtro) più un
 * `role="listbox"`/`role="option"` con `aria-activedescendant` a
 * scorrimento (roving, sul campo di ricerca) per le frecce/Invio/Escape.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var i18n = ( window.LogicooFormFrontendData && window.LogicooFormFrontendData.i18n ) || {};

	var uid = 0;

	/**
	 * @return {string}
	 */
	function nextId() {
		uid += 1;

		return 'logicoo-form-combobox-' + uid;
	}

	/**
	 * @param {string} text Testo da normalizzare per il confronto.
	 * @return {string}
	 */
	function normalize( text ) {
		return String( text || '' ).toLocaleLowerCase();
	}

	/**
	 * Traccia VE (fase TEST) — il pulsante visibile prende il posto della `<select>` anche per tastiera e
	 * lettori di schermo: nome = etichetta del campo + valore mostrato; descrizione e stato d'errore copiati dalla
	 * `<select>` (dove li scrivono il server e `form-core.js`) a ogni cambio; la `<select>` esce dal giro del Tab e
	 * dall'albero di accessibilità e passa al pulsante il fuoco che riceve (link del riepilogo, clic sull'etichetta).
	 * Prima il Tab si fermava due volte e il pulsante non aveva né etichetta né messaggio.
	 *
	 * @param {HTMLSelectElement} select  `<select>` reale.
	 * @param {HTMLElement}       trigger Pulsante visibile.
	 * @param {HTMLElement}       valueEl Testo del valore dentro il pulsante.
	 * @return {void}
	 */
	function linkToField( select, trigger, valueEl ) {
		var label = select.labels && select.labels.length ? select.labels[ 0 ] : null;
		var names = [ 'aria-describedby', 'aria-invalid' ];

		if ( label && select.id ) {
			if ( ! label.id ) {
				label.id = select.id + '-label';
			}

			valueEl.id = select.id + '-value';
			trigger.setAttribute( 'aria-labelledby', label.id + ' ' + valueEl.id );
		}

		select.tabIndex = -1;
		select.setAttribute( 'aria-hidden', 'true' );

		function mirror() {
			names.forEach( function ( name ) {
				if ( select.hasAttribute( name ) ) {
					trigger.setAttribute( name, select.getAttribute( name ) );
				} else {
					trigger.removeAttribute( name );
				}
			} );
		}

		mirror();

		if ( window.MutationObserver ) {
			new window.MutationObserver( mirror ).observe( select, { attributes: true, attributeFilter: names } );
		}

		select.addEventListener( 'focus', function () {
			trigger.focus();
		} );
	}

	/**
	 * @param {HTMLSelectElement} select Controllo `<select>` da potenziare.
	 * @return {void}
	 */
	function enhance( select ) {
		if ( select.dataset.logicooFormEnhanced ) {
			return;
		}

		select.dataset.logicooFormEnhanced = '1';

		var multiple = select.multiple;

		// Solo le opzioni reali (mai il segnaposto `value=""`, presente solo
		// in modalità singola — vedi `Fields\SelectField::render()`).
		var sourceOptions = Array.prototype.slice.call( select.querySelectorAll( 'option:not([value=""])' ) );
		var placeholderOption = select.querySelector( 'option[value=""]' );
		var placeholderText   = placeholderOption
			? placeholderOption.textContent
			: ( i18n.selectPlaceholderMultiple || 'Select one or more options…' );

		var wrapper = document.createElement( 'div' );
		wrapper.className = 'logicoo-form-combobox';
		select.insertAdjacentElement( 'beforebegin', wrapper );
		wrapper.appendChild( select );

		var listboxId = nextId();

		var trigger = document.createElement( 'button' );
		trigger.type = 'button';
		trigger.className = 'logicoo-form-select logicoo-form-combobox-trigger';
		trigger.setAttribute( 'aria-haspopup', 'listbox' );
		trigger.setAttribute( 'aria-expanded', 'false' );
		trigger.setAttribute( 'aria-controls', listboxId );

		var triggerValue = document.createElement( 'span' );
		triggerValue.className = 'logicoo-form-combobox-trigger-value';
		trigger.appendChild( triggerValue );

		var popup = document.createElement( 'div' );
		popup.className = 'logicoo-form-combobox-popup';
		popup.hidden = true;

		var search = document.createElement( 'input' );
		search.type = 'text';
		search.className = 'logicoo-form-combobox-search';
		search.setAttribute( 'role', 'searchbox' );
		search.setAttribute( 'placeholder', i18n.selectSearchPlaceholder || 'Search…' );
		search.setAttribute( 'aria-label', i18n.selectSearchLabel || 'Search among options' );
		search.setAttribute( 'aria-controls', listboxId );
		search.setAttribute( 'aria-autocomplete', 'list' );
		search.setAttribute( 'autocomplete', 'off' );

		var listbox = document.createElement( 'ul' );
		listbox.className = 'logicoo-form-combobox-listbox';
		listbox.setAttribute( 'role', 'listbox' );
		listbox.id = listboxId;

		if ( multiple ) {
			listbox.setAttribute( 'aria-multiselectable', 'true' );
		}

		var empty = document.createElement( 'li' );
		empty.className = 'logicoo-form-combobox-empty';
		empty.hidden = true;
		empty.textContent = i18n.selectSearchNoResults || 'No results.';

		popup.appendChild( search );
		popup.appendChild( listbox );
		listbox.appendChild( empty );

		wrapper.appendChild( trigger );
		wrapper.appendChild( popup );
		linkToField( select, trigger, triggerValue );

		/*
		 * Ogni voce del listbox è un `<option>` reale del `<select>` nativo
		 * più il proprio `<li>` visibile — un `Map` li tiene appaiati, mai
		 * una ricostruzione dei dati a partire dal DOM del widget.
		 */
		var rows = sourceOptions.map( function ( option ) {
			var li = document.createElement( 'li' );
			li.className   = 'logicoo-form-combobox-option';
			li.id          = nextId();
			li.setAttribute( 'role', 'option' );
			li.setAttribute( 'aria-selected', option.selected ? 'true' : 'false' );
			li.textContent = option.textContent;
			listbox.insertBefore( li, empty );

			return { option: option, li: li };
		} );

		var open   = false;
		var active = -1; // Indice in `rows` (solo tra le voci attualmente visibili).

		/**
		 * @return {Object[]} Sottoinsieme di `rows` non nascosto dal filtro.
		 */
		function visibleRows() {
			return rows.filter( function ( row ) {
				return ! row.li.hidden;
			} );
		}

		/**
		 * Sposta l'evidenziazione da tastiera (`aria-activedescendant` sul
		 * campo di ricerca, mai lo stato "selezionato") su `row`.
		 *
		 * @param {Object|null} row Riga da evidenziare, o `null` per nessuna.
		 * @return {void}
		 */
		function setActive( row ) {
			rows.forEach( function ( r ) {
				r.li.classList.remove( 'logicoo-form-combobox-option--active' );
			} );

			if ( row ) {
				row.li.classList.add( 'logicoo-form-combobox-option--active' );
				row.li.scrollIntoView( { block: 'nearest' } );
				search.setAttribute( 'aria-activedescendant', row.li.id );
			} else {
				search.removeAttribute( 'aria-activedescendant' );
			}

			active = row ? visibleRows().indexOf( row ) : -1;
		}

		/**
		 * @return {void}
		 */
		function applyFilter() {
			var query = normalize( search.value.trim() );

			rows.forEach( function ( row ) {
				row.li.hidden = '' !== query && -1 === normalize( row.option.textContent ).indexOf( query );
			} );

			var visible = visibleRows();
			empty.hidden = 0 !== visible.length;

			setActive( visible.length ? visible[ 0 ] : null );
		}

		/**
		 * Aggiorna il testo mostrato sul pulsante innescante in base allo
		 * stato reale del `<select>` nativo — mai un proprio stato duplicato,
		 * così resta corretto anche dopo una modifica esterna (es. reset del
		 * form, ripristino di un'entry salvata al caricamento).
		 *
		 * @return {void}
		 */
		function syncTriggerLabel() {
			if ( multiple ) {
				var selected = Array.prototype.slice.call( select.selectedOptions || [] );

				if ( ! selected.length ) {
					triggerValue.textContent = placeholderText;
					triggerValue.classList.add( 'logicoo-form-combobox-trigger-value--placeholder' );
				} else if ( 1 === selected.length ) {
					triggerValue.textContent = selected[ 0 ].textContent;
					triggerValue.classList.remove( 'logicoo-form-combobox-trigger-value--placeholder' );
				} else {
					var template = i18n.comboboxSelectedMany || '{count} selected';
					triggerValue.textContent = template.replace( '{count}', String( selected.length ) );
					triggerValue.classList.remove( 'logicoo-form-combobox-trigger-value--placeholder' );
				}

				rows.forEach( function ( row ) {
					row.li.setAttribute( 'aria-selected', row.option.selected ? 'true' : 'false' );
				} );

				return;
			}

			if ( select.value ) {
				triggerValue.textContent = select.options[ select.selectedIndex ].textContent;
				triggerValue.classList.remove( 'logicoo-form-combobox-trigger-value--placeholder' );
			} else {
				triggerValue.textContent = placeholderText;
				triggerValue.classList.add( 'logicoo-form-combobox-trigger-value--placeholder' );
			}

			rows.forEach( function ( row ) {
				row.li.setAttribute( 'aria-selected', row.option === select.options[ select.selectedIndex ] ? 'true' : 'false' );
			} );
		}

		/**
		 * @return {void}
		 */
		function fireChange() {
			select.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}

		/**
		 * Muta il `<select>` nativo e dispatcha `change` — `syncTriggerLabel()`
		 * non è richiamata qui direttamente: il listener `change` registrato
		 * più sotto se ne occupa già, sia per questo caso sia per una
		 * modifica esterna al `<select>` (reset del form, ripristino di
		 * un'entry salvata) — un'unica via, mai duplicata.
		 *
		 * @param {Object} row Riga scelta.
		 * @return {void}
		 */
		function choose( row ) {
			if ( multiple ) {
				row.option.selected = ! row.option.selected;
				fireChange();
				// In modalità multipla il popup resta aperto: l'utente può
				// continuare a scegliere altre opzioni senza riaprirlo.
				return;
			}

			select.value = row.option.value;
			fireChange();
			close( true );
		}

		/**
		 * Apre il popup partendo dall'elenco completo (nessun filtro
		 * residuo dalla volta precedente) e con l'evidenziazione da
		 * tastiera già sull'opzione corrente — in modalità singola, non
		 * genericamente la prima della lista: chi riapre il popup su un
		 * campo già valorizzato si aspetta di trovare le frecce pronte a
		 * partire da lì, non dall'inizio.
		 *
		 * @return {void}
		 */
		function openPopup() {
			if ( open ) {
				return;
			}

			open = true;
			popup.hidden = false;
			trigger.setAttribute( 'aria-expanded', 'true' );
			search.value = '';
			applyFilter();

			if ( ! multiple && select.value ) {
				var current = rows.filter( function ( row ) {
					return row.option.value === select.value;
				} )[ 0 ];

				if ( current ) {
					setActive( current );
				}
			}

			search.focus();
		}

		/**
		 * @param {boolean} [returnFocus] Se riportare il focus sul pulsante.
		 * @return {void}
		 */
		function close( returnFocus ) {
			if ( ! open ) {
				return;
			}

			open = false;
			popup.hidden = true;
			trigger.setAttribute( 'aria-expanded', 'false' );
			setActive( null );

			if ( returnFocus ) {
				trigger.focus();
			}
		}

		trigger.addEventListener( 'click', function () {
			if ( open ) {
				close( false );
			} else {
				openPopup();
			}
		} );

		trigger.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key || 'Enter' === event.key || ' ' === event.key ) {
				event.preventDefault();
				openPopup();
			}
		} );

		rows.forEach( function ( row ) {
			row.li.addEventListener( 'mousedown', function ( event ) {
				// Impedisce al `mousedown` di spostare il focus fuori dal
				// campo di ricerca prima del `click` che segue — altrimenti
				// il `focusout` del wrapper (sotto) chiuderebbe il popup
				// prima ancora che la scelta venga registrata.
				event.preventDefault();
			} );

			row.li.addEventListener( 'click', function () {
				choose( row );
			} );
		} );

		search.addEventListener( 'input', applyFilter );

		search.addEventListener( 'keydown', function ( event ) {
			var visible = visibleRows();

			if ( 'ArrowDown' === event.key ) {
				event.preventDefault();

				if ( ! visible.length ) {
					return;
				}

				setActive( visible[ Math.min( active + 1, visible.length - 1 ) ] );
			} else if ( 'ArrowUp' === event.key ) {
				event.preventDefault();

				if ( ! visible.length ) {
					return;
				}

				setActive( visible[ Math.max( active - 1, 0 ) ] );
			} else if ( 'Home' === event.key && visible.length ) {
				event.preventDefault();
				setActive( visible[ 0 ] );
			} else if ( 'End' === event.key && visible.length ) {
				event.preventDefault();
				setActive( visible[ visible.length - 1 ] );
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();

				if ( active >= 0 && visible[ active ] ) {
					choose( visible[ active ] );
				}
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				close( true );
			} else if ( 'Tab' === event.key ) {
				close( false );
			}
		} );

		wrapper.addEventListener( 'focusout', function ( event ) {
			if ( ! wrapper.contains( event.relatedTarget ) ) {
				close( false );
			}
		} );

		document.addEventListener( 'mousedown', function ( event ) {
			if ( open && ! wrapper.contains( event.target ) ) {
				close( false );
			}
		} );

		// Il `<select>` nativo può cambiare per una via diversa dal widget
		// (reset del form, ripristino di un'entry salvata) — riallinea
		// sempre l'etichetta mostrata invece di fidarsi di un proprio stato.
		select.addEventListener( 'change', syncTriggerLabel );

		/*
		 * Il pulsante innescante (un `<button>`, mai parte della validazione
		 * nativa di per sé) riflette lo stato `:invalid` del `<select>` reale
		 * sottostante — stesso segnale visivo già in uso per gli altri campi
		 * (`.logicoo-form-was-validated .logicoo-form-select:invalid` in
		 * `base.css`), qui applicato manualmente perché il bordo rosso non
		 * potrebbe altrimenti mai comparire su un elemento invisibile.
		 * L'evento nativo `invalid` scatta solo da `checkValidity()`/
		 * `reportValidity()`/un tentativo di submit — mai da solo, quindi non
		 * anticipa la stessa condizione "solo dopo un primo tentativo" già
		 * imposta da `validation.js::validateScope()` sul resto del form.
		 */
		select.addEventListener( 'invalid', function () {
			trigger.classList.add( 'logicoo-form-combobox-trigger--invalid' );
		} );
		select.addEventListener( 'change', function () {
			if ( select.checkValidity() ) {
				trigger.classList.remove( 'logicoo-form-combobox-trigger--invalid' );
			}
		} );

		syncTriggerLabel();
	}

	/**
	 * Pulsante "×" per svuotare la scelta di un campo Selezione (singola o
	 * multipla, nativo o combobox): visibile solo con almeno un valore
	 * scelto, muta il `<select>` reale e dispatcha `input`+`change` come ogni
	 * altra interazione, quindi condizioni/calcoli/riepilogo/validazione si
	 * aggiornano da soli.
	 *
	 * @param {HTMLSelectElement} select Controllo `<select>` del campo.
	 * @return {void}
	 */
	function addClearButton( select ) {
		if ( select.dataset.logicooFormClearable ) {
			return;
		}

		select.dataset.logicooFormClearable = '1';

		var host = select.closest( '.logicoo-form-combobox' );

		if ( ! host ) {
			host = document.createElement( 'div' );
			host.className = 'logicoo-form-select-wrap';
			select.insertAdjacentElement( 'beforebegin', host );
			host.appendChild( select );
		}

		host.classList.add( 'logicoo-form-has-clear' );

		if ( select.multiple && host.classList.contains( 'logicoo-form-select-wrap' ) ) {
			host.classList.add( 'logicoo-form-has-clear--multiple' );
		}

		var button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'logicoo-form-select-clear';
		button.setAttribute( 'aria-label', i18n.selectClear || 'Clear selection' );
		button.title = i18n.selectClear || 'Clear selection';
		button.textContent = '×';
		button.hidden = true;
		host.appendChild( button );

		function hasValue() {
			return Array.prototype.some.call( select.options, function ( option ) {
				return option.selected && '' !== option.value;
			} );
		}

		function sync() {
			button.hidden = ! hasValue();
		}

		button.addEventListener( 'click', function () {
			if ( select.multiple ) {
				Array.prototype.forEach.call( select.options, function ( option ) {
					option.selected = false;
				} );
			} else {
				var emptyIndex = Array.prototype.findIndex.call( select.options, function ( option ) {
					return '' === option.value;
				} );

				select.selectedIndex = emptyIndex;
			}

			select.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );

			var focusTarget = host.querySelector( '.logicoo-form-combobox-trigger' ) || select;
			focusTarget.focus();
		} );

		select.addEventListener( 'change', sync );

		if ( select.form ) {
			select.form.addEventListener( 'reset', function () {
				window.setTimeout( sync, 0 );
			} );
		}

		sync();
	}

	/**
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		rootEl.querySelectorAll( '.logicoo-form-select[data-searchable="1"]' ).forEach( enhance );
		rootEl.querySelectorAll( '.logicoo-form-field--select select.logicoo-form-select' ).forEach( addClearButton );
	}

	LFF.SelectSearch = {
		init: init,
		initIn: init
	};
} )( window.LogicooFormFrontend );
