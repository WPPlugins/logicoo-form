/**
 * Inizializza il color picker nativo di WordPress (Iris/`wp-color-picker`)
 * su ogni campo colore del pannello admin — sostituisce il controllo
 * `<input type="color">` del browser (dipendente dal sistema operativo,
 * senza un campo hex affidabile su tutte le piattaforme) con lo stesso
 * widget usato ovunque in wp-admin: campo di testo che accetta un valore
 * esadecimale digitato direttamente (es. `#ffffff`), più selettore visuale.
 *
 * Il campo resta un `<input type="text">` semplice se questo script non
 * viene eseguito (JavaScript disattivato): l'amministratore può comunque
 * digitare un colore esadecimale a mano, la sanitizzazione server-side
 * (`Sanitization\ColorSanitizer`) resta invariata e autorevole in ogni caso.
 */
( function ( $ ) {
	'use strict';

	function init() {
		if ( ! $ || ! $.fn || ! $.fn.wpColorPicker ) {
			return;
		}

		$( '.logicoo-form-color-picker' ).wpColorPicker();

		bindOutsideClickClose();
		bindSingleOpenAtATime();
	}

	/**
	 * Un picker è aperto quando la sua `.iris-picker` è visibile, non quando
	 * porta la classe `wp-picker-open`: Iris apre la palette in due modi. Un
	 * click sullo swatch (`.wp-color-result`) imposta la classe (sullo
	 * swatch, mai sul contenitore `.wp-picker-container`) **e** mostra
	 * `.iris-picker`; il focus sul campo esadecimale (sempre visibile, vedi
	 * `form-settings.css`) mostra `.iris-picker` senza toccare la classe. Un
	 * controllo basato sulla classe non vedrebbe i picker aperti nel secondo
	 * modo, e ne resterebbero aperti più di uno. `.wpColorPicker('close')`
	 * chiude in entrambi i casi.
	 */
	function isPickerOpen( $container ) {
		var $picker = $container.find( '.iris-picker' );

		return 0 !== $picker.length && $picker.is( ':visible' );
	}

	/**
	 * Chiude ogni altro picker già aperto nel momento in cui lo swatch di uno
	 * nuovo viene cliccato, o si porta il focus sul suo campo esadecimale —
	 * registrato dopo `.wpColorPicker()`, quindi eseguito dopo che Iris ha
	 * già applicato/tolto `wp-picker-open` al pulsante swatch cliccato,
	 * lasciandone invariato lo stato e chiudendo solo gli altri.
	 *
	 * Vale anche per il campo esadecimale di un *altro* colore (sempre
	 * visibile, si può cliccare senza aprire prima il suo picker):
	 * `bindOutsideClickClose()` sotto ignora deliberatamente ogni click
	 * dentro un *qualunque* `.wp-picker-container` per evitare la race da
	 * reflow descritta lì. Sul campo esadecimale si reagisce a `focus`, mai a
	 * `mousedown` (stessa race): `focus` scatta a fuoco già assegnato, e il
	 * reflow causato dalla chiusura degli altri non può più spostare il
	 * bersaglio del click in corso.
	 *
	 * @return {void}
	 */
	function bindSingleOpenAtATime() {
		$( '.logicoo-form-color-picker' ).each( function () {
			var $container = $( this ).closest( '.wp-picker-container' );

			function closeOthers() {
				$( '.logicoo-form-color-picker' ).each( function () {
					var $other = $( this ).closest( '.wp-picker-container' );

					if ( $other.is( $container ) || ! isPickerOpen( $other ) ) {
						return;
					}

					$( this ).wpColorPicker( 'close' );
				} );
			}

			$container.find( '.wp-color-result' ).on( 'click.logicooFormColorPickerSwatch', closeOthers );
			$container.find( '.wp-picker-input-wrap input.wp-color-picker' ).on( 'focus.logicooFormColorPickerHex', closeOthers );
		} );
	}

	/**
	 * Il popup con la tavolozza a gradiente deve chiudersi cliccando fuori
	 * dal selettore di colore. Il pannello rende permanentemente visibile
	 * `.wp-picker-input-wrap` (campo esadecimale + "Pulisci", normalmente
	 * nascosto da WordPress finché il picker non è "aperto" — vedi
	 * `form-settings.css`), quindi non ci si può più affidare al solo
	 * meccanismo interno nativo per la chiusura; qui viene implementato
	 * esplicitamente tramite l'API pubblica del widget
	 * (`.wpColorPicker('close')`, esposta da Iris/wp-color-picker), senza
	 * duplicare la sua logica interna: chiudere un picker già chiuso non ha
	 * alcun effetto, quindi anche se il meccanismo nativo di WordPress
	 * dovesse funzionare in parte, questo handler resta un rinforzo
	 * innocuo, mai una duplicazione dannosa. Su `mousedown` (non `click`),
	 * che si innesca prima nella sequenza mouse-down → focus/blur → click di
	 * eventuali altri controlli sulla pagina (es. il picker a tavolozza di
	 * Iris stesso, che sposta il focus al proprio interno).
	 *
	 * @return {void}
	 */
	function bindOutsideClickClose() {
		$( document ).on( 'mousedown.logicooFormColorPicker', function ( event ) {
			/*
			 * Race da reflow: se il `mousedown` cade su un *altro* selettore
			 * colore (es. lo swatch di "Indietro" mentre quello di "Avanti"
			 * è aperto), chiudere qui il picker già aperto accorcia il
			 * layout *durante* il gesto di click, spostando le coordinate
			 * sotto il cursore tra `mousedown` e `click`: il `click` finisce
			 * su un altro elemento e il nuovo picker non si apre. La
			 * transizione swatch-a-swatch resta gestita da
			 * `bindSingleOpenAtATime()` sotto, sul `click` (dopo che Iris ha
			 * già aperto il nuovo picker su un layout ancora stabile) — qui
			 * ci si limita al vero "click fuori da ogni picker", l'unico
			 * caso in cui chiudere su `mousedown` è sicuro (nessun gesto di
			 * click concorrente su un bersaglio nelle vicinanze).
			 */
			if ( 0 !== $( event.target ).closest( '.wp-picker-container' ).length ) {
				return;
			}

			$( '.logicoo-form-color-picker' ).each( function () {
				var $container = $( this ).closest( '.wp-picker-container' );

				if ( ! $container.length || ! isPickerOpen( $container ) ) {
					return;
				}

				if ( $container.is( event.target ) || 0 !== $container.has( event.target ).length ) {
					return;
				}

				$( this ).wpColorPicker( 'close' );
			} );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )( window.jQuery );
