/**
 * Meta box "Configurazione form" — raggruppamento visivo del gruppo
 * "Pulsanti" (Avanti/Indietro/Invia/Cancella firma/Salva e continua).
 *
 * Progressive enhancement puramente presentazionale: sposta i
 * `<p class="logicoo-form-settings-field">` già renderizzati da
 * `FormSettingsMetaBox` dentro nuovi contenitori (`appendChild`, mai
 * `cloneNode`), senza toccare `name`/`id`/`value` di alcun controllo — il
 * salvataggio (`FormSettingsMetaBox::save()`) legge $_POST per nome, non
 * per posizione nel DOM, quindi non è mai influenzato da questo script.
 * Senza JavaScript il fieldset "Pulsanti" resta la lista piatta originale,
 * nessuna funzionalità persa.
 */
window.LogicooFormFormSettings = window.LogicooFormFormSettings || {};

( function () {
	'use strict';

	// Un riquadro per pulsante: next/prev/submit, "clear" (pulsante "Cancella" del campo "Firma
	// digitale") e "save_continue" (pulsante "Salva e continua", SV-XXX). Un pulsante non elencato
	// qui finirebbe con i suoi campi nel gruppo "shared".
	var ROLE_PATTERN = /^_logicoo_form_(next|prev|submit|clear|save_continue)_(.+)$/;
	var WIDE_ROLES = { text: true, full_width: true };
	var GROUP_ORDER = [ 'next', 'prev', 'submit', 'clear', 'save_continue' ];

	function initButtonGroups() {
		var fieldset = document.querySelector( '.logicoo-form-settings-group[data-group="buttons"]' );

		if ( ! fieldset ) {
			return;
		}

		var data = window.LogicooFormFormSettingsData || {};
		var labels = data.buttonLabels || {};
		var fields = Array.prototype.slice.call( fieldset.querySelectorAll( ':scope > p.logicoo-form-settings-field' ) );

		if ( ! fields.length ) {
			return;
		}

		var buckets = { next: [], prev: [], submit: [], clear: [], save_continue: [] };
		var shared = [];
		var radiusField = null;

		fields.forEach( function ( field ) {
			var control = field.querySelector( 'input, select, textarea' );
			var match = control && control.id ? control.id.match( ROLE_PATTERN ) : null;

			if ( ! match ) {
				if ( control && '_logicoo_form_button_radius' === control.id ) {
					radiusField = field;
				} else {
					shared.push( field );
				}
				return;
			}

			buckets[ match[ 1 ] ].push( { field: field, role: match[ 2 ] } );
		} );

		var groupsWrap = document.createElement( 'div' );
		groupsWrap.className = 'logicoo-form-button-groups';

		GROUP_ORDER.forEach( function ( key ) {
			var entries = buckets[ key ];

			if ( ! entries.length ) {
				return;
			}

			groupsWrap.appendChild( buildGroup( key, entries, labels[ key ] || key ) );
		} );

		var legend = fieldset.querySelector( 'legend' );

		if ( legend && legend.nextSibling ) {
			legend.parentNode.insertBefore( groupsWrap, legend.nextSibling );
		} else {
			fieldset.appendChild( groupsWrap );
		}

		if ( radiusField ) {
			groupsWrap.parentNode.insertBefore( radiusField, groupsWrap.nextSibling );
		}
	}

	/**
	 * @param {string} key     `next`/`prev`/`submit`.
	 * @param {Array}  entries Campi appartenenti a questo pulsante.
	 * @param {string} label   Etichetta del gruppo (i18n).
	 * @return {Element}
	 */
	function buildGroup( key, entries, label ) {
		var group = document.createElement( 'div' );
		group.className = 'logicoo-form-button-group';
		group.setAttribute( 'data-button', key );

		var header = document.createElement( 'div' );
		header.className = 'logicoo-form-button-group-header';

		var title = document.createElement( 'span' );
		title.className = 'logicoo-form-button-group-title';
		title.textContent = label;

		header.appendChild( title );
		group.appendChild( header );

		var fieldsWrap = document.createElement( 'div' );
		fieldsWrap.className = 'logicoo-form-button-group-fields';

		entries.forEach( function ( entry ) {
			if ( WIDE_ROLES[ entry.role ] ) {
				entry.field.classList.add( 'logicoo-form-settings-field--wide' );
			}

			fieldsWrap.appendChild( entry.field );
		} );

		group.appendChild( fieldsWrap );

		return group;
	}

	/**
	 * Controllo `media` del logo PDF (`FormMetaSchema::media_field()`,
	 * `FormSettingsMetaBox::render_media()`, PD-003/PD-004) —
	 * apre il frame nativo `wp.media`, aggiorna l'input nascosto e
	 * l'anteprima alla selezione. Modulo indipendente da `initButtonGroups()`
	 * (nessuna dipendenza dal fieldset "Pulsanti"): esce silenziosamente se
	 * `wp.media` non è disponibile (script non caricato su questa schermata)
	 * invece di lanciare un errore, stesso principio "mai un JS che rompe il
	 * resto della pagina" già seguito altrove nel progetto.
	 */
	function initMediaPickers() {
		if ( 'undefined' === typeof wp || ! wp.media ) {
			return;
		}

		var i18n = ( window.LogicooFormFormSettingsData || {} ).media || {};

		document.querySelectorAll( '.logicoo-form-media-field' ).forEach( function ( wrap ) {
			var input = wrap.querySelector( 'input[type="hidden"]' );
			var preview = wrap.querySelector( '.logicoo-form-media-preview' );
			var selectButton = wrap.querySelector( '.logicoo-form-media-select' );
			var removeButton = wrap.querySelector( '.logicoo-form-media-remove' );
			var frame = null;

			if ( ! input || ! preview || ! selectButton || ! removeButton ) {
				return;
			}

			selectButton.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				if ( ! frame ) {
					frame = wp.media( {
						title: i18n.title || '',
						button: { text: i18n.button || '' },
						library: { type: 'image' },
						multiple: false,
					} );

					frame.on( 'select', function () {
						var attachment = frame.state().get( 'selection' ).first().toJSON();

						input.value = attachment.id;

						while ( preview.firstChild ) {
							preview.removeChild( preview.firstChild );
						}

						var img = document.createElement( 'img' );
						img.src = ( attachment.sizes && attachment.sizes.medium ) ? attachment.sizes.medium.url : attachment.url;
						preview.appendChild( img );

						removeButton.hidden = false;
					} );
				}

				frame.open();
			} );

			removeButton.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				input.value = '0';

				while ( preview.firstChild ) {
					preview.removeChild( preview.firstChild );
				}

				removeButton.hidden = true;
			} );
		} );
	}

	/*
	 * QC-001/QC-003 — sezione "Funzioni": le impostazioni di una funzione spenta si nascondono, e ogni cambio
	 * d'interruttore si annuncia con `logicoo-form-builder:feature-changed` (`detail: { id, enabled }`) perché il
	 * builder, sulla stessa pagina, mostri o nasconda subito ciò che dipende dalla funzione.
	 */
	function initFeatureToggles() {
		document.querySelectorAll( '[data-lf-feature-toggle]' ).forEach( function ( toggle ) {
			var id = toggle.getAttribute( 'data-lf-feature-toggle' );
			var settings = document.querySelector( '[data-lf-feature-settings="' + id + '"]' );
			var panelLink = document.querySelector( '[data-lf-feature-panel="' + id + '"]' );

			function panelTarget() {
				return panelLink ? document.getElementById( panelLink.getAttribute( 'href' ).slice( 1 ) ) : null;
			}

			function apply() {
				if ( settings ) {
					settings.hidden = ! toggle.checked;
				}

				// QU-C2: "Open settings" solo con la funzione accesa e le impostazioni dell'addon presenti nella pagina.
				if ( panelLink ) {
					panelLink.hidden = ! toggle.checked || ! panelTarget();
				}
			}

			if ( panelLink ) {
				panelLink.addEventListener( 'click', function ( event ) {
					var target = panelTarget();
					var bar = document.getElementById( 'wpadminbar' );

					if ( ! target ) {
						return;
					}

					event.preventDefault();

					if ( ! target.hasAttribute( 'tabindex' ) && ! /^(a|button|input|select|textarea)$/i.test( target.tagName ) ) {
						target.setAttribute( 'tabindex', '-1' );
					}

					window.scrollTo( 0, Math.max( 0, target.getBoundingClientRect().top + window.pageYOffset - ( bar ? bar.offsetHeight : 0 ) - 16 ) );
					target.focus( { preventScroll: true } );
				} );
			}

			apply();

			toggle.addEventListener( 'change', function () {
				apply();
				document.dispatchEvent(
					new CustomEvent( 'logicoo-form-builder:feature-changed', { detail: { id: id, enabled: toggle.checked } } )
				);
			} );
		} );
	}

	function init() {
		initButtonGroups();
		initMediaPickers();
		initFeatureToggles();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
