/**
 * Formulario frontend — reCAPTCHA v2/v3 per formulario.
 *
 * Nessuno script esterno caricato finché non serve davvero: lo script
 * ufficiale di Google (`https://www.google.com/recaptcha/api.js`, chiamata
 * remota dichiarata in docs/SECURITY.md) viene iniettato via JS solo
 * se questa pagina contiene effettivamente il markup reCAPTCHA emesso da
 * `Frontend\FormRenderer::render_recaptcha()` — mai incondizionatamente per
 * ogni pagina con uno shortcode `[logicoo_form]`, anche se il formulario
 * in questione non ha reCAPTCHA attivo.
 *
 * - v2: il contenitore `.g-recaptcha` (con `data-sitekey`) viene rilevato e
 *   renderizzato automaticamente dallo script di Google al caricamento —
 *   nessuna chiamata `grecaptcha.render()` esplicita necessaria qui.
 * - v3: invisibile — un token fresco viene richiesto immediatamente prima di
 *   ogni invio (`refreshToken()`, richiamato da `form-core.js`), non al
 *   caricamento della pagina (i token v3 scadono dopo pochi minuti).
 *
 * **Gestione esplicita degli errori**: se lo script non si carica o
 * `grecaptcha.execute()` fallisce, `refreshToken()` rigetta la Promise —
 * `form-core.js` mostra un messaggio chiaro all'utente, mai un invio
 * silenziosamente bloccato senza spiegazione.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var BASE_URL = 'https://www.google.com/recaptcha/api.js';

	/**
	 * Cache delle Promise di caricamento script, per URL — evita di
	 * iniettare due volte lo stesso `<script>` se più formulari v2/v3
	 * compaiono nella stessa pagina.
	 *
	 * @type {Object<string, Promise<void>>}
	 */
	var loading = {};

	/**
	 * @param {string} src URL dello script da caricare.
	 * @return {Promise<void>}
	 */
	function loadScript( src ) {
		if ( loading[ src ] ) {
			return loading[ src ];
		}

		loading[ src ] = new Promise( function ( resolve, reject ) {
			var script = document.createElement( 'script' );

			script.src = src;
			script.async = true;

			script.addEventListener( 'load', function () {
				resolve();
			} );

			script.addEventListener( 'error', function () {
				reject( new Error( 'logicoo-form-recaptcha-load-failed' ) );
			} );

			document.head.appendChild( script );
		} );

		return loading[ src ];
	}

	/**
	 * Avvia il caricamento dello script v2 se questo formulario ne contiene
	 * il markup — non blocca nulla, il widget si renderizza da solo appena
	 * lo script è pronto.
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {void}
	 */
	function init( rootEl ) {
		if ( rootEl.querySelector( '[data-logicoo-form-recaptcha="v2"]' ) ) {
			loadScript( BASE_URL ).catch( function () {
				// Errore silenzioso al caricamento: il widget resta assente,
				// il visitatore vede il campo mancante ed è comunque libero di
				// tentare l'invio — la verifica server-side (`RecaptchaVerifier`)
				// rifiuterà la submission con un messaggio chiaro,
				// che è il punto in cui l'errore diventa visibile all'utente.
			} );
		}
	}

	/**
	 * Richiede un token v3 fresco e lo scrive nel campo hidden, subito prima
	 * dell'invio — no-op (risolve subito) se questo formulario non usa v3.
	 *
	 * @param {HTMLElement} rootEl Contenitore `.logicoo-form`.
	 * @return {Promise<void>}
	 */
	function refreshToken( rootEl ) {
		var input = rootEl.querySelector( '[data-logicoo-form-recaptcha="v3"]' );

		if ( ! input ) {
			return Promise.resolve();
		}

		var siteKey = input.getAttribute( 'data-recaptcha-sitekey' );

		return loadScript( BASE_URL + '?render=' + encodeURIComponent( siteKey ) ).then( function () {
			return new Promise( function ( resolve, reject ) {
				if ( ! window.grecaptcha || 'function' !== typeof window.grecaptcha.ready ) {
					reject( new Error( 'logicoo-form-recaptcha-unavailable' ) );
					return;
				}

				window.grecaptcha.ready( function () {
					window.grecaptcha
						.execute( siteKey, { action: 'logicoo_form_submit' } )
						.then( function ( token ) {
							input.value = token;
							resolve();
						} )
						.catch( reject );
				} );
			} );
		} );
	}

	LFF.Recaptcha = {
		init: init,
		refreshToken: refreshToken
	};
} )( window.LogicooFormFrontend );
