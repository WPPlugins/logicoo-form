/**
 * Avviso di modifiche non salvate nella schermata di modifica del form (UC, docs/ARCHITECTURE.md §40).
 *
 * Builder, impostazioni, notifiche, limiti, funzioni e pannelli degli addon scrivono tutti in campi del form `#post`:
 * basta confrontarne il contenuto. Il riferimento si prende al primo gesto dell'utente (`pointerdown`/`keydown` in
 * cattura, prima che il gesto cambi qualcosa), non al caricamento: un pannello che finisce di prepararsi dopo `load`
 * non causa un falso avviso, e senza gesti non c'è nulla da perdere. All'uscita, se il contenuto è diverso, la finestra
 * di conferma del browser (il testo non si può scegliere). Un salvataggio vero spegne l'avviso, come fa WordPress per
 * il titolo (`post.js`); cestino e anteprima lo lasciano acceso.
 *
 * @package LogicooForm
 */

( function ( window, document ) {
	'use strict';

	var VOLATILE_NAMES = [ '_wp_http_referer', '_wp_original_http_referer', 'referredby', 'cur_mm', 'cur_jj', 'cur_aa', 'cur_hh', 'cur_mn' ];

	/**
	 * Voci che cambiano senza l'utente: nonce (rinnovati dall'heartbeat), riferimenti, data corrente.
	 *
	 * @param {string} name Nome del campo.
	 * @return {boolean}
	 */
	function isVolatile( name ) {
		return -1 !== name.indexOf( 'nonce' ) || -1 !== VOLATILE_NAMES.indexOf( name );
	}

	/**
	 * Forma canonica di un valore JSON (oggetti con le chiavi in ordine): il server scrive la struttura con
	 * `wp_json_encode()` (`<\/a>`), il builder con `JSON.stringify()` (`</a>`) appena salva nel suo stato. Stesso
	 * contenuto, testo diverso: senza questa forma ogni gesto nel builder sembrerebbe una modifica.
	 *
	 * @param {string} value Valore del campo.
	 * @return {string} Il valore canonico, o il valore com'è se non è un oggetto o una lista JSON.
	 */
	function canonical( value ) {
		var first = value.replace( /^\s+/, '' ).charAt( 0 );
		var parsed;

		if ( '{' !== first && '[' !== first ) {
			return value;
		}

		try {
			parsed = JSON.parse( value );
		} catch ( error ) {
			return value;
		}

		return JSON.stringify( parsed, function ( key, item ) {
			if ( item && 'object' === typeof item && ! Array.isArray( item ) ) {
				return Object.keys( item ).sort().reduce( function ( sorted, k ) {
					sorted[ k ] = item[ k ];
					return sorted;
				}, {} );
			}

			return item;
		} );
	}

	/**
	 * Contenuto del form come lo invierebbe il browser (controlli disattivati esclusi), voci escluse a parte.
	 *
	 * @param {HTMLFormElement} form         Form da fotografare.
	 * @param {Function}        FormDataCtor Costruttore `FormData` (iniettabile nei test).
	 * @return {string}
	 */
	function snapshot( form, FormDataCtor ) {
		var parts = [];
		var entries = new FormDataCtor( form ).entries();
		var entry;

		for ( entry = entries.next(); ! entry.done; entry = entries.next() ) {
			var name = entry.value[ 0 ];
			var value = entry.value[ 1 ];

			if ( isVolatile( name ) ) {
				continue;
			}

			if ( 'string' !== typeof value ) {
				value = '[file:' + ( value.name || '' ) + ':' + ( value.size || 0 ) + ':' + ( value.lastModified || 0 ) + ']';
			} else {
				value = canonical( value );
			}

			parts.push( JSON.stringify( [ name, value ] ) );
		}

		return parts.join( '\n' );
	}

	/**
	 * Collega l'avviso al form.
	 *
	 * @param {Window}          win  Finestra.
	 * @param {Document}        doc  Documento.
	 * @param {HTMLFormElement} form Form `#post`.
	 * @return {{ isDirty: Function }} Stato, per i test.
	 */
	function watch( win, doc, form ) {
		var baseline = null;
		var saving = false;

		function capture() {
			if ( null === baseline ) {
				baseline = snapshot( form, win.FormData );
			}
		}

		function isDirty() {
			return ! saving && null !== baseline && snapshot( form, win.FormData ) !== baseline;
		}

		doc.addEventListener( 'pointerdown', capture, true );
		doc.addEventListener( 'keydown', capture, true );

		// In bolla sul documento: dopo i gestori di WordPress e del plugin sul form, che possono annullare l'invio.
		doc.addEventListener( 'submit', function ( event ) {
			var target = form.getAttribute( 'target' ) || '';
			var submitter = event.submitter;

			if ( event.target !== form || event.defaultPrevented ) {
				return;
			}

			if ( ( submitter && 'post-preview' === submitter.id ) || ( '' !== target && '_self' !== target ) ) {
				return;
			}

			saving = true;
		} );

		win.addEventListener( 'beforeunload', function ( event ) {
			if ( isDirty() ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );

		// Ritorno con "indietro" dalla cache del browser: la pagina riparte come appena aperta.
		win.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				saving = false;
				baseline = null;
			}
		} );

		return { isDirty: isDirty };
	}

	window.LogicooFormUnsavedChanges = {
		canonical: canonical,
		isVolatile: isVolatile,
		snapshot: snapshot,
		watch: watch,
	};

	var postForm = document.getElementById( 'post' );

	if ( postForm && window.FormData ) {
		watch( window, document, postForm );
	}
}( window, document ) );
