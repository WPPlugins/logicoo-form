/**
 * Costruttore di Formulario — stato in memoria.
 *
 * Nessun framework: oggetto di stato sincronizzato in un
 * `<textarea hidden>` ad ogni modifica, inviato al salvataggio con il
 * resto del form di modifica post nativo di WordPress.
 */
window.LogicooFormBuilder = window.LogicooFormBuilder || {};

( function ( LFB, cfg ) {
	'use strict';

	var listeners = [];
	var REPEATER = 'repeater';

	function isGroup( field ) {
		return !! field && REPEATER === field.type;
	}

	function childrenOf( field ) {
		if ( ! Array.isArray( field.fields ) ) {
			field.fields = [];
		}

		return field.fields;
	}

	function emptyPage() {
		return { title: '', disabled: false, fields: [] };
	}

	function normalizeStructure( parsed ) {
		if ( ! parsed || ! Array.isArray( parsed.pages ) || 0 === parsed.pages.length ) {
			return { pages: [ emptyPage() ] };
		}

		parsed.pages.forEach( function ( page ) {
			if ( ! Array.isArray( page.fields ) ) {
				page.fields = [];
			}

			if ( 'string' !== typeof page.title ) {
				page.title = '';
			}

			page.disabled = !! page.disabled;
		} );

		return parsed;
	}

	var State = {
		data: { pages: [ emptyPage() ] },
		formId: 0,
		textareaEl: null,
		activeFieldId: null,

		/**
		 * Valore sentinella per `afterFieldId` in `quickAddField()`: distingue
		 * "inserisci all'inizio della pagina" (nessun campo precedente, ma non
		 * l'equivalente di "nessuna preferenza" — quello resta `null`/`undefined`,
		 * che significa "in fondo alla pagina").
		 */
		PLACE_AT_START: '__logicoo_form_page_start__',

		init: function ( containerEl ) {
			this.formId = containerEl.getAttribute( 'data-form-id' );
			this.textareaEl = document.getElementById( 'logicoo-form-builder-structure' );

			var raw = this.textareaEl ? this.textareaEl.value : '';
			var parsed = null;

			try {
				parsed = raw ? JSON.parse( raw ) : null;
			} catch ( error ) {
				parsed = null;
			}

			this.data = normalizeStructure( parsed );
		},

		onChange: function ( fn ) {
			listeners.push( fn );
		},

		notify: function () {
			this.sync();
			listeners.forEach( function ( fn ) {
				fn();
			} );

			// QC-023: gli addon sanno che la struttura è cambiata e la rileggono con `LFB.getStructure()`.
			document.dispatchEvent(
				new CustomEvent( 'logicoo-form-builder:structure-changed', { detail: { formId: parseInt( this.formId, 10 ) || 0 } } )
			);
		},

		sync: function () {
			if ( this.textareaEl ) {
				this.textareaEl.value = JSON.stringify( this.data );
			}
		},

		/*
		 * B-02: un id nuovo non deve mai coincidere con uno già presente
		 * (campi e sotto-campi): si rigenera finché non è libero. Il server
		 * corregge comunque un duplicato al salvataggio (`Form\StructureSanitizer`).
		 */
		randomId: function () {
			var used = this.usedIds();
			var id;

			do {
				id = 'f' + Math.floor( Math.random() * 99999 );
			} while ( used[ id ] );

			return id;
		},

		usedIds: function () {
			var used = {};

			this.getAllFieldsDeep().forEach( function ( entry ) {
				used[ entry.field.id ] = true;

				( Array.isArray( entry.field.sub ) ? entry.field.sub : [] ).forEach( function ( sub ) {
					used[ sub.id ] = true;
				} );
			} );

			return used;
		},

		/**
		 * RP-002/RP-003 (docs/ARCHITECTURE.md §31.5): se un tipo può stare in un gruppo ripetibile. L'elenco arriva
		 * dal PHP (`Fields\RepeaterField::builder_child_types()`).
		 *
		 * @param {string} typeKey Tipo di campo.
		 * @return {boolean}
		 */
		canNest: function ( typeKey ) {
			return -1 !== ( cfg.repeaterChildTypes || [] ).indexOf( typeKey );
		},

		isGroup: isGroup,

		addPage: function () {
			this.data.pages.push( emptyPage() );
			this.notify();
		},

		removePage: function ( pageIndex ) {
			if ( this.data.pages.length <= 1 ) {
				return;
			}

			this.data.pages.splice( pageIndex, 1 );
			this.notify();
		},

		/**
		 * RO-001/RO-002: sposta una pagina, con titolo, stato e campi, all'indice finale `to`. Indici fuori dai
		 * limiti o uguali: nessun effetto e nessun ridisegno.
		 *
		 * @param {number} from Indice attuale della pagina.
		 * @param {number} to   Indice finale.
		 * @return {boolean} Se la pagina è stata spostata.
		 */
		movePage: function ( from, to ) {
			var count = this.data.pages.length;

			if ( ! Number.isInteger( from ) || ! Number.isInteger( to ) || from === to || from < 0 || to < 0 || from >= count || to >= count ) {
				return false;
			}

			this.data.pages.splice( to, 0, this.data.pages.splice( from, 1 )[ 0 ] );
			this.notify();

			return true;
		},

		togglePageDisabled: function ( pageIndex ) {
			var page = this.data.pages[ pageIndex ];

			if ( ! page ) {
				return;
			}

			page.disabled = ! page.disabled;
			this.notify();
		},

		setPageTitle: function ( pageIndex, title ) {
			var page = this.data.pages[ pageIndex ];

			if ( ! page ) {
				return;
			}

			page.title = title;
			this.notify();
		},

		/**
		 * PC-001 — condizioni di una pagina ("mostra questa pagina se…"). Una lista vuota toglie `conditions` e
		 * `cond_logic`: la struttura di una pagina senza condizioni resta quella di prima.
		 *
		 * @param {number}   pageIndex  Indice della pagina.
		 * @param {Object[]} conditions Condizioni `{ target, type, val }`.
		 */
		setPageConditions: function ( pageIndex, conditions ) {
			var page = this.data.pages[ pageIndex ];

			if ( ! page ) {
				return;
			}

			if ( Array.isArray( conditions ) && conditions.length ) {
				page.conditions = conditions;
				page.cond_logic = 'or' === page.cond_logic ? 'or' : 'and';
			} else {
				delete page.conditions;
				delete page.cond_logic;
			}

			this.notify();
		},

		/**
		 * @param {number} pageIndex Indice della pagina.
		 * @param {string} logic     `and` oppure `or`; ignorato per una pagina senza condizioni.
		 */
		setPageCondLogic: function ( pageIndex, logic ) {
			var page = this.data.pages[ pageIndex ];

			if ( ! page || ! Array.isArray( page.conditions ) || ! page.conditions.length ) {
				return;
			}

			page.cond_logic = 'or' === logic ? 'or' : 'and';
			this.notify();
		},

		quickAddField: function ( typeKey, pageIndex, afterFieldId ) {
			var typeInfo = cfg.fieldTypes[ typeKey ];

			if ( ! typeInfo ) {
				return null;
			}

			var field = this.newField( typeKey, typeInfo );
			var page = this.data.pages[ pageIndex ];

			if ( ! page ) {
				return null;
			}

			var after = afterFieldId && this.PLACE_AT_START !== afterFieldId ? this.locate( afterFieldId ) : null;

			if ( after && after.groupId && ! this.canNest( typeKey ) ) {
				// Un tipo che non entra in un gruppo va subito dopo il gruppo.
				after = this.locate( after.groupId );
			}

			if ( this.PLACE_AT_START === afterFieldId ) {
				page.fields.unshift( field );
			} else if ( after ) {
				after.list.splice( after.index + 1, 0, field );
			} else {
				page.fields.push( field );
			}

			this.activeFieldId = field.id;
			this.notify();

			return field;
		},

		/**
		 * Aggiunge in fondo a un gruppo ripetibile un campo di un tipo ammesso (RP-002).
		 *
		 * @param {string} typeKey Tipo di campo.
		 * @param {string} groupId Id del gruppo.
		 * @return {Object|null} Il campo creato.
		 */
		quickAddToGroup: function ( typeKey, groupId ) {
			var typeInfo = cfg.fieldTypes[ typeKey ];
			var group = this.getField( groupId );

			if ( ! typeInfo || ! isGroup( group ) || ! this.canNest( typeKey ) ) {
				return null;
			}

			var field = this.newField( typeKey, typeInfo );

			childrenOf( group ).push( field );
			this.activeFieldId = field.id;
			this.notify();

			return field;
		},

		newField: function ( typeKey, typeInfo ) {
			var field = JSON.parse( JSON.stringify( typeInfo[ 'default' ] ) );
			field.id = this.randomId();
			field.type = typeKey;

			if ( 'text2col' === typeKey && Array.isArray( field.sub ) ) {
				var self = this;
				var taken = {};
				field.sub.forEach( function ( sub ) {
					do {
						sub.id = self.randomId();
					} while ( taken[ sub.id ] || sub.id === field.id );
					taken[ sub.id ] = true;
				} );
			}

			return field;
		},

		removeField: function ( fieldId ) {
			var loc = this.locate( fieldId );

			if ( ! loc ) {
				return;
			}

			var removed = loc.list.splice( loc.index, 1 )[ 0 ];
			var activeId = this.activeFieldId;
			var removedActiveChild = isGroup( removed ) && childrenOf( removed ).some( function ( child ) {
				return child.id === activeId;
			} );

			if ( activeId === fieldId || removedActiveChild ) {
				this.activeFieldId = null;
			}

			this.notify();
		},

		/**
		 * Posizione di un campo, anche dentro un gruppo ripetibile: la lista che lo contiene (`page.fields` o
		 * `group.fields`), l'indice e l'id del gruppo (`''` al primo livello).
		 *
		 * @param {string} fieldId Id del campo.
		 * @return {{pageIndex: number, list: Object[], index: number, groupId: string}|null}
		 */
		locate: function ( fieldId ) {
			for ( var p = 0; p < this.data.pages.length; p++ ) {
				var fields = this.data.pages[ p ].fields;

				for ( var f = 0; f < fields.length; f++ ) {
					if ( fields[ f ].id === fieldId ) {
						return { pageIndex: p, list: fields, index: f, groupId: '' };
					}

					if ( isGroup( fields[ f ] ) ) {
						var children = childrenOf( fields[ f ] );

						for ( var c = 0; c < children.length; c++ ) {
							if ( children[ c ].id === fieldId ) {
								return { pageIndex: p, list: children, index: c, groupId: fields[ f ].id };
							}
						}
					}
				}
			}

			return null;
		},

		findFieldLocation: function ( fieldId ) {
			var loc = this.locate( fieldId );

			return loc ? { pageIndex: loc.pageIndex, fieldIndex: loc.index, groupId: loc.groupId } : null;
		},

		getField: function ( fieldId ) {
			var loc = this.locate( fieldId );

			return loc ? loc.list[ loc.index ] : null;
		},

		/**
		 * @param {string} fieldId Id di un campo.
		 * @return {string} Id del gruppo che lo contiene, `''` se è al primo livello o non esiste.
		 */
		groupIdOf: function ( fieldId ) {
			var groupId = '';

			this.getAllFieldsDeep().forEach( function ( entry ) {
				if ( entry.field.id === fieldId ) {
					groupId = entry.groupId;
				}
			} );

			return groupId;
		},

		/**
		 * Tutti i campi, con i figli di ogni gruppo subito dopo il gruppo (`groupId` = id del gruppo, `''` al primo
		 * livello).
		 *
		 * @return {Array<{field: Object, pageIndex: number, groupId: string}>}
		 */
		getAllFieldsDeep: function () {
			var all = [];

			this.data.pages.forEach( function ( page, pageIndex ) {
				page.fields.forEach( function ( field ) {
					all.push( { field: field, pageIndex: pageIndex, groupId: '' } );

					if ( isGroup( field ) ) {
						childrenOf( field ).forEach( function ( child ) {
							all.push( { field: child, pageIndex: pageIndex, groupId: field.id } );
						} );
					}
				} );
			} );

			return all;
		},

		/**
		 * Campi di primo livello. I figli dei gruppi ripetibili non ci sono (RP-020: i selettori di un campo singolo
		 * non li offrono): chi li deve vedere usa `getAllFieldsDeep()`.
		 *
		 * @return {Array<{field: Object, pageIndex: number}>}
		 */
		getAllFieldsFlat: function () {
			var all = [];

			this.data.pages.forEach( function ( page, pageIndex ) {
				page.fields.forEach( function ( field ) {
					all.push( { field: field, pageIndex: pageIndex } );
				} );
			} );

			return all;
		},

		/**
		 * SC-005/§15.7: vero se una qualunque opzione di un qualunque campo a
		 * scelta del form è a scaglioni — indipendentemente da dove si trovi
		 * rispetto al campo Totale che si sta editando (`sum_all` somma
		 * automaticamente OGNI campo a scelta del form, non solo quelli
		 * esplicitamente collegati, quindi il conflitto è sempre globale).
		 *
		 * @return {boolean}
		 */
		hasAnyTieredOption: function () {
			return this.getAllFieldsDeep().some( function ( entry ) {
				var f = entry.field;

				if ( -1 === [ 'radio', 'checkbox', 'select' ].indexOf( f.type ) || ! Array.isArray( f.options ) ) {
					return false;
				}

				return f.options.some( function ( opt ) {
					return opt && 'object' === typeof opt && 'tiered' === opt.pricing_mode;
				} );
			} );
		},

		/**
		 * SC-005/§15.7: vero se un qualunque campo **Totale valore/i** (mai
		 * "Totale quantità", `total_quantity` — quel tipo somma solo campi
		 * Quantità, non tocca mai le opzioni di Radio/Casella di controllo/
		 * Selezione, quindi non può mai entrare in conflitto con un'opzione a
		 * scaglioni: nessun motivo di restringerne l'uso) ha `sum_all` attivo.
		 *
		 * @return {boolean}
		 */
		hasAnySumAllTotal: function () {
			return this.getAllFieldsFlat().some( function ( entry ) {
				return 'total' === entry.field.type && !! entry.field.sum_all;
			} );
		},

		moveFieldUp: function ( fieldId ) {
			this.moveWithinOrAcrossPages( fieldId, -1 );
		},

		moveFieldDown: function ( fieldId ) {
			this.moveWithinOrAcrossPages( fieldId, 1 );
		},

		moveWithinOrAcrossPages: function ( fieldId, direction ) {
			var loc = this.locate( fieldId );

			if ( ! loc ) {
				return;
			}

			if ( loc.groupId ) {
				var target = loc.index + direction;
				var moving = loc.list.splice( loc.index, 1 )[ 0 ];

				if ( target >= 0 && target <= loc.list.length ) {
					loc.list.splice( target, 0, moving );
				} else {
					// Oltre il primo o l'ultimo figlio il campo esce dal gruppo, subito prima o dopo (RP-002).
					var group = this.locate( loc.groupId );
					group.list.splice( group.index + ( direction < 0 ? 0 : 1 ), 0, moving );
				}

				this.notify();
				return;
			}

			var page = this.data.pages[ loc.pageIndex ];
			var newIndex = loc.index + direction;

			if ( newIndex >= 0 && newIndex < page.fields.length ) {
				var field = page.fields.splice( loc.index, 1 )[ 0 ];
				page.fields.splice( newIndex, 0, field );
				this.notify();
				return;
			}

			var targetPageIndex = loc.pageIndex + direction;

			if ( targetPageIndex < 0 || targetPageIndex >= this.data.pages.length ) {
				return;
			}

			var movedField = page.fields.splice( loc.index, 1 )[ 0 ];
			var targetPage = this.data.pages[ targetPageIndex ];

			if ( direction < 0 ) {
				targetPage.fields.push( movedField );
			} else {
				targetPage.fields.unshift( movedField );
			}

			this.notify();
		},

		moveFieldToPageEnd: function ( fieldId, pageIndex ) {
			var loc = this.locate( fieldId );

			if ( ! loc ) {
				return;
			}

			var field = loc.list.splice( loc.index, 1 )[ 0 ];
			this.data.pages[ pageIndex ].fields.push( field );
			this.notify();
		},

		/**
		 * Sposta un campo in fondo a un gruppo ripetibile, se il suo tipo vi è ammesso (RP-002, RP-003).
		 *
		 * @param {string} fieldId Id del campo.
		 * @param {string} groupId Id del gruppo.
		 * @return {boolean} Se lo spostamento è avvenuto.
		 */
		moveIntoGroup: function ( fieldId, groupId ) {
			var loc = this.locate( fieldId );
			var group = this.getField( groupId );

			if ( ! loc || ! isGroup( group ) || fieldId === groupId || ! this.canNest( loc.list[ loc.index ].type ) ) {
				return false;
			}

			var field = loc.list.splice( loc.index, 1 )[ 0 ];
			childrenOf( group ).push( field );
			this.notify();

			return true;
		},

		moveFieldBefore: function ( fieldId, targetFieldId ) {
			this.moveRelativeTo( fieldId, targetFieldId, 0 );
		},

		moveFieldAfter: function ( fieldId, targetFieldId ) {
			this.moveRelativeTo( fieldId, targetFieldId, 1 );
		},

		moveRelativeTo: function ( fieldId, targetFieldId, offset ) {
			if ( fieldId === targetFieldId ) {
				return;
			}

			var loc = this.locate( fieldId );
			var targetLoc = this.locate( targetFieldId );

			if ( ! loc || ! targetLoc || targetLoc.groupId === fieldId ) {
				return;
			}

			// Un tipo che non entra in un gruppo (o un gruppo stesso) si mette prima o dopo il gruppo (RP-003).
			if ( targetLoc.groupId && ! this.canNest( loc.list[ loc.index ].type ) ) {
				targetFieldId = targetLoc.groupId;
			}

			var field = loc.list.splice( loc.index, 1 )[ 0 ];

			targetLoc = this.locate( targetFieldId );
			targetLoc.list.splice( targetLoc.index + offset, 0, field );
			this.notify();
		},

		updateFieldProperty: function ( fieldId, key, value ) {
			var field = this.getField( fieldId );

			if ( ! field ) {
				return;
			}

			field[ key ] = value;
			this.notify();
		},

		updateSubFieldProperty: function ( fieldId, subIndex, key, value ) {
			var field = this.getField( fieldId );

			if ( ! field || ! Array.isArray( field.sub ) || ! field.sub[ subIndex ] ) {
				return;
			}

			field.sub[ subIndex ][ key ] = value;
			this.notify();
		}
	};

	// A-03: escape unico dell'admin (`assets/admin/js/escape.js`, dipendenza dichiarata
	// di questo script). `escapeAttr` dove il valore finisce in un attributo.
	LFB.escapeHtml = window.LogicooFormEscape.html;
	LFB.escapeAttr = window.LogicooFormEscape.attr;

	/*
	 * QC-001/QC-003, RP-001 (docs/ARCHITECTURE.md §31.6): funzioni accese per il form. L'interruttore vive nella meta
	 * box "Configurazione formulario", sulla stessa pagina: se c'è, è lui la fonte; altrimenti lo stato salvato
	 * (`LogicooFormBuilderData.features`). `form-settings.js` annuncia ogni cambio con
	 * `logicoo-form-builder:feature-changed`.
	 */
	var typeGates = { repeater: 'repeater' };
	var gateListeners = [];
	var FEATURE_PATTERN = /^[a-z0-9][a-z0-9_-]{0,63}$/;

	var Features = {
		isEnabled: function ( id ) {
			var toggle = document.querySelector( '[data-lf-feature-toggle="' + id + '"]' );

			return toggle ? toggle.checked : !! ( cfg.features || {} )[ id ];
		},

		/**
		 * QC-003, UR-C5: lega la voce di tavolozza di un tipo di campo a una funzione: si mostra solo con la funzione
		 * accesa. Vale anche dopo il primo disegno della tavolozza (`onGatesChange`). API pubblica (contratto §1.1).
		 *
		 * @param {string} typeKey   Tipo di campo.
		 * @param {string} featureId Id della funzione (`Form\FormFeatures`).
		 * @return {boolean} Se la chiamata è valida.
		 */
		gateType: function ( typeKey, featureId ) {
			if ( 'string' !== typeof typeKey || '' === typeKey || 'string' !== typeof featureId || ! FEATURE_PATTERN.test( featureId ) ) {
				return false;
			}

			typeGates[ typeKey ] = featureId;
			gateListeners.forEach( function ( fn ) {
				fn( typeKey );
			} );

			return true;
		},

		/**
		 * UR-C5 (interna, fuori dal contratto): chi disegna la tavolozza si fa avvisare dei legami nuovi.
		 *
		 * @param {Function} fn Riceve il tipo appena legato.
		 */
		onGatesChange: function ( fn ) {
			if ( 'function' === typeof fn ) {
				gateListeners.push( fn );
			}
		},

		isTypeAvailable: function ( typeKey ) {
			return ! typeGates[ typeKey ] || this.isEnabled( typeGates[ typeKey ] );
		},

		/**
		 * QC-022: configurazione strutturata di una funzione registrata con `config` (`Form\AddonConfig`), come
		 * salvata o come l'ha lasciata l'ultimo `setConfig()`.
		 *
		 * @param {string} id Id della funzione.
		 * @return {*} Dati, `null` se mai salvati o se la funzione non ha `config`.
		 */
		getConfig: function ( id ) {
			var configs = cfg.featureConfigs || {};

			return Object.prototype.hasOwnProperty.call( configs, id ) ? configs[ id ] : null;
		},

		/**
		 * QC-022: il pannello di un addon consegna la sua configurazione; si salva con il form (la ripulisce la
		 * funzione `sanitize` dell'addon). Solo per le funzioni registrate con `config`.
		 *
		 * @param {string} id   Id della funzione.
		 * @param {*}      data Dati serializzabili in JSON.
		 * @return {boolean} Se la configurazione è stata accettata.
		 */
		setConfig: function ( id, data ) {
			var configs = cfg.featureConfigs || {};
			var form = State.textareaEl ? State.textareaEl.form : document.getElementById( 'post' );
			var json;

			if ( 'string' !== typeof id || ! FEATURE_PATTERN.test( id ) || ! Object.prototype.hasOwnProperty.call( configs, id ) || ! form ) {
				return false;
			}

			try {
				json = JSON.stringify( data );
			} catch ( error ) {
				return false;
			}

			if ( 'string' !== typeof json ) {
				return false;
			}

			var name = 'logicoo_form_addon_config[' + id + ']';
			var input = form.querySelector( 'input[type="hidden"][name="' + name + '"]' );

			if ( ! input ) {
				input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				form.appendChild( input );
			}

			input.value = json;
			configs[ id ] = JSON.parse( json );

			return true;
		}
	};

	/**
	 * QC-023 (docs/ARCHITECTURE.md §34.3): struttura attuale del builder, non ancora salvata, come la salverebbe
	 * adesso (`{ pages: [ { title, disabled, fields } ] }`, figli dei gruppi in `fields`; `cond_logic` e `conditions`
	 * solo nelle pagine con condizioni, PC-008). È una copia: modificarla
	 * non cambia il builder.
	 *
	 * @return {Object}
	 */
	LFB.getStructure = function () {
		return JSON.parse( JSON.stringify( State.data ) );
	};

	/*
	 * QU-C3 (core 1.8.0, docs/ARCHITECTURE.md §56.8): avvisi del builder per gli addon. Un avviso per `source`, solo
	 * testo, in un contenitore in testa al builder con una regione `aria-live` che lo annuncia.
	 */
	var NOTICE_TYPES = [ 'info', 'warning' ];
	var NOTICE_SOURCE = /^[a-z0-9-]{1,64}$/;

	function noticeArea() {
		var builder = document.getElementById( 'logicoo-form-builder' );

		if ( ! builder ) {
			return null;
		}

		var area = builder.querySelector( '.logicoo-form-builder-notices' );

		if ( ! area ) {
			area = document.createElement( 'div' );
			area.className = 'logicoo-form-builder-notices';
			area.innerHTML = '<div class="screen-reader-text" aria-live="polite" data-role="notice-live"></div>';
			builder.insertBefore( area, builder.firstChild );
		}

		return area;
	}

	/**
	 * @param {string} source  Slug dell'addon (`/^[a-z0-9-]{1,64}$/`): un avviso nuovo della stessa fonte sostituisce il precedente.
	 * @param {Object} options `{ message, type: 'info'|'warning', action?: { label, callback }, dismiss?: { label?, callback? } }`:
	 *                         `dismiss` dà al pulsante di chiusura un'etichetta propria e una funzione chiamata dopo la
	 *                         chiusura fatta con quel pulsante (QU-M5, 2026-11-17).
	 * @return {Function} Chiude l'avviso (nessun effetto se è già chiuso o sostituito).
	 */
	LFB.notify = function ( source, options ) {
		var noop = function () {};
		var area = noticeArea();

		if ( 'string' !== typeof source || ! NOTICE_SOURCE.test( source ) || ! options || 'string' !== typeof options.message || '' === options.message.trim() || ! area ) {
			window.console.warn( 'Logicoo Form: notify() richiede uno slug e un messaggio.' );
			return noop;
		}

		var previous = area.querySelector( '[data-notice-source="' + source + '"]' );

		if ( previous ) {
			previous.parentNode.removeChild( previous );
		}

		var notice = document.createElement( 'div' );
		var text = document.createElement( 'p' );
		var buttons = document.createElement( 'p' );
		var dismiss = document.createElement( 'button' );
		var type = -1 !== NOTICE_TYPES.indexOf( options.type ) ? options.type : 'info';
		var action = options.action && 'string' === typeof options.action.label && 'function' === typeof options.action.callback ? options.action : null;
		var custom = options.dismiss && 'object' === typeof options.dismiss ? options.dismiss : {};
		var dismissLabel = 'string' === typeof custom.label && '' !== custom.label.trim() ? custom.label : ( ( cfg.i18n && cfg.i18n.noticeDismiss ) || 'Dismiss' );
		var close = function () {
			if ( notice.parentNode ) {
				notice.parentNode.removeChild( notice );
			}
		};

		notice.className = 'notice notice-' + type + ' inline logicoo-form-builder-notice';
		notice.setAttribute( 'data-notice-source', source );
		text.textContent = options.message;
		notice.appendChild( text );

		if ( action ) {
			var run = document.createElement( 'button' );

			run.type = 'button';
			run.className = 'button';
			run.textContent = action.label;
			run.addEventListener( 'click', function () {
				close();
				action.callback();
			} );
			buttons.appendChild( run );
			buttons.appendChild( document.createTextNode( ' ' ) );
		}

		dismiss.type = 'button';
		dismiss.className = 'button-link';
		dismiss.textContent = dismissLabel;
		dismiss.addEventListener( 'click', function () {
			close();

			if ( 'function' === typeof custom.callback ) {
				custom.callback();
			}
		} );
		buttons.appendChild( dismiss );
		notice.appendChild( buttons );
		area.appendChild( notice );

		// Svuotare e riscrivere fa rileggere lo stesso testo anche quando un avviso uguale sostituisce il precedente.
		var live = area.querySelector( '[data-role="notice-live"]' );

		live.textContent = '';
		window.setTimeout( function () {
			live.textContent = options.message;
		}, 50 );

		return close;
	};

	LFB.cfg = cfg;
	LFB.State = State;
	LFB.Features = Features;
} )( window.LogicooFormBuilder, window.LogicooFormBuilderData || { fieldTypes: {}, i18n: {} } );
