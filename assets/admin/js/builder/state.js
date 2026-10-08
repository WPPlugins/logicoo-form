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

			this.data.pages.forEach( function ( page ) {
				page.fields.forEach( function ( field ) {
					used[ field.id ] = true;

					( Array.isArray( field.sub ) ? field.sub : [] ).forEach( function ( sub ) {
						used[ sub.id ] = true;
					} );
				} );
			} );

			return used;
		},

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

		quickAddField: function ( typeKey, pageIndex, afterFieldId ) {
			var typeInfo = cfg.fieldTypes[ typeKey ];

			if ( ! typeInfo ) {
				return null;
			}

			var field = JSON.parse( JSON.stringify( typeInfo['default'] ) );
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

			var page = this.data.pages[ pageIndex ];

			if ( ! page ) {
				return null;
			}

			if ( this.PLACE_AT_START === afterFieldId ) {
				page.fields.unshift( field );
			} else if ( afterFieldId ) {
				var idx = page.fields.findIndex( function ( f ) {
					return f.id === afterFieldId;
				} );
				page.fields.splice( idx + 1, 0, field );
			} else {
				page.fields.push( field );
			}

			this.activeFieldId = field.id;
			this.notify();

			return field;
		},

		removeField: function ( fieldId ) {
			var loc = this.findFieldLocation( fieldId );

			if ( ! loc ) {
				return;
			}

			this.data.pages[ loc.pageIndex ].fields.splice( loc.fieldIndex, 1 );

			if ( this.activeFieldId === fieldId ) {
				this.activeFieldId = null;
			}

			this.notify();
		},

		findFieldLocation: function ( fieldId ) {
			for ( var p = 0; p < this.data.pages.length; p++ ) {
				var fields = this.data.pages[ p ].fields;

				for ( var f = 0; f < fields.length; f++ ) {
					if ( fields[ f ].id === fieldId ) {
						return { pageIndex: p, fieldIndex: f };
					}
				}
			}

			return null;
		},

		getField: function ( fieldId ) {
			var loc = this.findFieldLocation( fieldId );

			return loc ? this.data.pages[ loc.pageIndex ].fields[ loc.fieldIndex ] : null;
		},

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
			return this.getAllFieldsFlat().some( function ( entry ) {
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
			var loc = this.findFieldLocation( fieldId );

			if ( ! loc ) {
				return;
			}

			var page = this.data.pages[ loc.pageIndex ];
			var newIndex = loc.fieldIndex + direction;

			if ( newIndex >= 0 && newIndex < page.fields.length ) {
				var field = page.fields.splice( loc.fieldIndex, 1 )[ 0 ];
				page.fields.splice( newIndex, 0, field );
				this.notify();
				return;
			}

			var targetPageIndex = loc.pageIndex + direction;

			if ( targetPageIndex < 0 || targetPageIndex >= this.data.pages.length ) {
				return;
			}

			var movedField = page.fields.splice( loc.fieldIndex, 1 )[ 0 ];
			var targetPage = this.data.pages[ targetPageIndex ];

			if ( direction < 0 ) {
				targetPage.fields.push( movedField );
			} else {
				targetPage.fields.unshift( movedField );
			}

			this.notify();
		},

		moveFieldToPageEnd: function ( fieldId, pageIndex ) {
			var loc = this.findFieldLocation( fieldId );

			if ( ! loc ) {
				return;
			}

			var field = this.data.pages[ loc.pageIndex ].fields.splice( loc.fieldIndex, 1 )[ 0 ];
			this.data.pages[ pageIndex ].fields.push( field );
			this.notify();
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

			var loc = this.findFieldLocation( fieldId );
			var targetLoc = this.findFieldLocation( targetFieldId );

			if ( ! loc || ! targetLoc ) {
				return;
			}

			var field = this.data.pages[ loc.pageIndex ].fields.splice( loc.fieldIndex, 1 )[ 0 ];
			var targetPage = this.data.pages[ targetLoc.pageIndex ];
			var newTargetIndex = targetPage.fields.findIndex( function ( f ) {
				return f.id === targetFieldId;
			} );

			targetPage.fields.splice( newTargetIndex + offset, 0, field );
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

	LFB.cfg = cfg;
	LFB.State = State;
} )( window.LogicooFormBuilder, window.LogicooFormBuilderData || { fieldTypes: {}, i18n: {} } );
