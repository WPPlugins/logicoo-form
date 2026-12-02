/**
 * Calendario del campo Data (traccia BK, BK-002…BK-012, docs/ARCHITECTURE.md §56.4).
 *
 * Il campo resta di testo: il pulsante "Choose a date" (stampato nascosto dal server) apre un calendario mensile
 * secondo lo schema "Date Picker Dialog" delle WAI-ARIA Authoring Practices. Le regole sono quelle di
 * `Validation\Rules\DateCalendarRules`, ricevute già normalizzate in `field.calendar` (con i messaggi già tradotti):
 * qui si replicano per disattivare i giorni e per `setCustomValidity()`; il server resta autorevole. "Oggi" si
 * calcola nel fuso del sito (`LogicooFormFrontendData.calendar.timezone`), non in quello del visitatore, così una
 * pagina in cache non porta date vecchie.
 *
 * `LFF.DateField` chiama `attach()` per ogni campo in modalità "Calendar" (anche nelle righe dei gruppi, BK-012) e
 * `validity()` dentro il proprio controllo della data.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF ) {
	'use strict';

	var data = window.LogicooFormFrontendData || {};
	var i18n = data.i18n || {};
	var site = data.calendar || {};
	var SEPARATOR = ' – ';
	var counter = 0;

	// ---- Date ISO (aaaa-mm-gg), sempre a mezzanotte UTC: nessun cambio dell'ora legale nei calcoli ----------------

	function pad( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	}

	function isoOf( year, month, day ) {
		return String( year ).padStart( 4, '0' ) + '-' + pad( month ) + '-' + pad( day );
	}

	function utc( iso ) {
		var p = iso.split( '-' );

		return new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] ) );
	}

	function isoFromDate( date ) {
		return isoOf( date.getUTCFullYear(), date.getUTCMonth() + 1, date.getUTCDate() );
	}

	function addDays( iso, days ) {
		var date = utc( iso );

		date.setUTCDate( date.getUTCDate() + days );

		return isoFromDate( date );
	}

	function addMonths( iso, months ) {
		var p = iso.split( '-' );
		var target = new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1 + months, 1 ) );
		var last = new Date( Date.UTC( target.getUTCFullYear(), target.getUTCMonth() + 1, 0 ) ).getUTCDate();

		return isoOf( target.getUTCFullYear(), target.getUTCMonth() + 1, Math.min( +p[ 2 ], last ) );
	}

	function weekday( iso ) {
		return utc( iso ).getUTCDay();
	}

	function daysBetween( from, to ) {
		return Math.round( ( utc( to ) - utc( from ) ) / 86400000 );
	}

	function formatRegex( format ) {
		return 'Y-m-d' === format ? /^\d{4}-\d{2}-\d{2}$/ : /^\d{2}\/\d{2}\/\d{4}$/;
	}

	/** Data nel formato del campo → ISO, oppure '' se il formato non è rispettato o la data non esiste. */
	function toIso( value, format ) {
		value = String( value || '' ).trim();

		if ( ! formatRegex( format ).test( value ) ) {
			return '';
		}

		var raw = value.split( 'Y-m-d' === format ? '-' : '/' ).map( Number );
		var parts = 'Y-m-d' === format ? [ raw[ 0 ], raw[ 1 ], raw[ 2 ] ] : ( 'm/d/Y' === format ? [ raw[ 2 ], raw[ 0 ], raw[ 1 ] ] : [ raw[ 2 ], raw[ 1 ], raw[ 0 ] ] );
		var iso = isoOf( parts[ 0 ], parts[ 1 ], parts[ 2 ] );

		return isoFromDate( utc( iso ) ) === iso && parts[ 1 ] >= 1 && parts[ 1 ] <= 12 ? iso : '';
	}

	function display( iso, format ) {
		var p = iso.split( '-' );

		if ( 'Y-m-d' === format ) {
			return iso;
		}

		return 'm/d/Y' === format ? p[ 1 ] + '/' + p[ 2 ] + '/' + p[ 0 ] : p[ 2 ] + '/' + p[ 1 ] + '/' + p[ 0 ];
	}

	function splitRange( value ) {
		var parts = String( value || '' ).trim().split( /\s*[–—]\s*|\s+-\s+/ );

		return 2 === parts.length && '' !== parts[ 0 ] && '' !== parts[ 1 ] ? parts : null;
	}

	/**
	 * Data e ora correnti nel fuso del sito: nome IANA con `Intl`, oppure scostamento "+01:00" (impostazione di
	 * WordPress senza città). `ms` serve ai test.
	 */
	function siteNow( timezone, ms ) {
		var now = new Date( undefined === ms ? Date.now() : ms );
		var offset = /^([+-])(\d{2}):(\d{2})$/.exec( timezone || '' );

		if ( ! offset && timezone && 'undefined' !== typeof Intl ) {
			try {
				var parts = {};

				new Intl.DateTimeFormat( 'en-GB', {
					timeZone: timezone,
					year: 'numeric',
					month: '2-digit',
					day: '2-digit',
					hour: '2-digit',
					minute: '2-digit',
					hourCycle: 'h23'
				} ).formatToParts( now ).forEach( function ( part ) {
					parts[ part.type ] = part.value;
				} );

				return { date: parts.year + '-' + parts.month + '-' + parts.day, time: ( '24' === parts.hour ? '00' : parts.hour ) + ':' + parts.minute };
			} catch ( e ) {
				// Fuso sconosciuto al browser: si ripiega su UTC, il server resta autorevole.
			}
		}

		var minutes = offset ? ( '-' === offset[ 1 ] ? -1 : 1 ) * ( +offset[ 2 ] * 60 + +offset[ 3 ] ) : 0;
		var shifted = new Date( now.getTime() + minutes * 60000 );

		return { date: isoFromDate( shifted ), time: pad( shifted.getUTCHours() ) + ':' + pad( shifted.getUTCMinutes() ) };
	}

	// ---- Regole: stesso comportamento di `DateCalendarRules` -----------------------------------------------------

	function windowOf( config, now ) {
		var offset = config.notice_days || 0;

		if ( config.cutoff && now.time >= config.cutoff ) {
			offset++;
		}

		// BK-006: preavviso 0 = oggi; i giorni passati non si scelgono mai.
		var start = addDays( now.date, offset );
		var notice = offset > 0;

		if ( config.start && config.start > start ) {
			start = config.start;
			notice = false;
		}

		var end = '';

		if ( 'days' === config.horizon_type ) {
			end = addDays( now.date, +config.horizon || 0 );
		} else if ( 'date' === config.horizon_type ) {
			end = config.horizon;
		}

		return { start: start, end: end, notice: notice };
	}

	function dayReason( iso, config, win, checkout ) {
		if ( win.start && iso < win.start ) {
			return 'before';
		}

		if ( win.end && iso > win.end ) {
			return 'after';
		}

		if ( checkout ) {
			return '';
		}

		if ( -1 !== ( config.weekdays_off || [] ).indexOf( weekday( iso ) ) ) {
			return 'weekday';
		}

		var monthDay = iso.slice( 5 );
		var exclusions = config.exclusions || [];

		for ( var i = 0; i < exclusions.length; i++ ) {
			var row = exclusions[ i ];

			if ( ! row.yearly ) {
				if ( iso >= row.from && iso <= row.to ) {
					return 'excluded';
				}

				continue;
			}

			var from = row.from.slice( 5 );
			var to = row.to.slice( 5 );
			var inside = from <= to ? ( monthDay >= from && monthDay <= to ) : ( monthDay >= from || monthDay <= to );

			if ( inside || ( row.from < row.to && addDays( row.from, 365 ) <= row.to ) ) {
				return 'excluded';
			}
		}

		// BK-009: giorni esauriti, arrivati dal server (`Picker.loadMonth()`), mai stampati nella pagina.
		if ( config.full_days && config.full_days[ iso ] ) {
			return 'full';
		}

		return '';
	}

	/**
	 * Quale messaggio per un giorno non permesso: stessa scelta di `DateCalendarRules::message_key()` sul server
	 * (VE, docs/ARCHITECTURE.md §60.2): una data nella frase solo se fissata nella configurazione, mai quella scelta.
	 */
	function reasonKey( reason, iso, config, win, inRange ) {
		if ( 'before' === reason ) {
			if ( config.start && win.start === config.start ) {
				return 'from';
			}

			return config.notice_days > 0 ? 'notice' : 'later';
		}

		if ( 'after' === reason ) {
			return 'date' === config.horizon_type ? 'until' : 'earlier';
		}

		if ( inRange ) {
			return 'in_range';
		}

		if ( 'weekday' === reason ) {
			return 'weekday_' + weekday( iso );
		}

		return 'full' === reason ? 'full_day' : 'excluded';
	}

	/** Testo di ripiego (modelli della configurazione) per una chiave, se il catalogo della pagina non l'ha. */
	function keyMessage( messages, key, win, format ) {
		if ( 'from' === key ) {
			return String( messages.from || '' ).replace( '{date}', display( win.start, format ) );
		}

		if ( 'until' === key ) {
			return String( messages.until || '' ).replace( '{date}', display( win.end, format ) );
		}

		if ( 0 === key.indexOf( 'weekday_' ) ) {
			return ( messages.weekday || [] )[ parseInt( key.slice( 8 ), 10 ) ] || '';
		}

		if ( 'full_day' === key ) {
			return messages.full_day || i18n.calendarFullDay || '';
		}

		return messages[ key ] || '';
	}

	/**
	 * Esito per il valore del campo: `{ key: '' }` se valido o se il formato di una data singola non è rispettato (lo
	 * dice già `date-field.js`, come `RealDateRule` sul server); altrimenti la chiave del messaggio, il codice del
	 * catalogo nella pagina (`cal_*` per un giorno, `range_*`/`too_long` per un intervallo) e il testo di ripiego.
	 */
	function result( value, config, format, now ) {
		var messages = config.messages || {};
		var win = windowOf( config, now );
		var none = { key: '', code: '', message: '' };
		var make = function ( key, day ) {
			return { key: key, code: day ? 'cal_' + key : key, message: keyMessage( messages, key, win, format ) };
		};

		value = String( value || '' ).trim();

		if ( '' === value ) {
			return none;
		}

		if ( ! config.range ) {
			var iso = toIso( value, format );
			var reason = iso ? dayReason( iso, config, win, false ) : '';

			return reason ? make( reasonKey( reason, iso, config, win, false ), true ) : none;
		}

		var parts = splitRange( value );
		var start = parts ? toIso( parts[ 0 ], format ) : '';
		var end = parts ? toIso( parts[ 1 ], format ) : '';

		if ( ! start || ! end ) {
			return make( 'range_format', false );
		}

		var nights = daysBetween( start, end );
		var unitNights = 'nights' === config.range_unit;

		if ( unitNights && nights < 1 ) {
			return make( 'range_after', false );
		}

		if ( nights < 0 ) {
			return make( 'range_on_or_after', false );
		}

		var length = unitNights ? nights : nights + 1;

		if ( config.range_min > 0 && length < config.range_min ) {
			return make( 'range_min', false );
		}

		if ( config.range_max > 0 && length > config.range_max ) {
			return make( 'range_max', false );
		}

		if ( nights > 3660 ) {
			return make( 'too_long', false );
		}

		for ( var day = start; day <= end; day = addDays( day, 1 ) ) {
			var dayReasonText = dayReason( day, config, win, config.checkout && day === end && unitNights );

			if ( dayReasonText ) {
				return make( reasonKey( dayReasonText, day, config, win, true ), true );
			}
		}

		return none;
	}

	/** Messaggio di ripiego per il valore del campo, '' se valido (usato dai test e se manca il catalogo). */
	function check( value, config, format, now ) {
		return result( value, config, format, now ).message;
	}

	/** Settimane del mese di `iso`, dal primo giorno della settimana del sito; `''` fuori dal mese. */
	function monthMatrix( iso, startOfWeek ) {
		var first = iso.slice( 0, 8 ) + '01';
		var lead = ( weekday( first ) - startOfWeek + 7 ) % 7;
		var days = daysBetween( first, addMonths( first, 1 ) );
		var weeks = [];
		var week = [];

		for ( var i = 0; i < lead; i++ ) {
			week.push( '' );
		}

		for ( var d = 0; d < days; d++ ) {
			week.push( addDays( first, d ) );

			if ( 7 === week.length ) {
				weeks.push( week );
				week = [];
			}
		}

		if ( week.length ) {
			while ( week.length < 7 ) {
				week.push( '' );
			}

			weeks.push( week );
		}

		return weeks;
	}

	/** Giorno da raggiungere con un tasto della griglia (APG), oppure '' per un tasto non gestito. */
	function keyTarget( key, iso, shift, startOfWeek ) {
		switch ( key ) {
			case 'ArrowLeft':
				return addDays( iso, -1 );
			case 'ArrowRight':
				return addDays( iso, 1 );
			case 'ArrowUp':
				return addDays( iso, -7 );
			case 'ArrowDown':
				return addDays( iso, 7 );
			case 'Home':
				return addDays( iso, -( ( weekday( iso ) - startOfWeek + 7 ) % 7 ) );
			case 'End':
				return addDays( iso, 6 - ( ( weekday( iso ) - startOfWeek + 7 ) % 7 ) );
			case 'PageUp':
				return addMonths( iso, shift ? -12 : -1 );
			case 'PageDown':
				return addMonths( iso, shift ? 12 : 1 );
		}

		return '';
	}

	// ---- Nomi nella lingua del sito -------------------------------------------------------------------------------

	/**
	 * M3c — lingua dei nomi di giorni e mesi: quella del documento, che un traduttore nel browser cambia (GTranslate
	 * scrive `<html lang="fr">`). I nomi finiscono anche in `aria-label` dei giorni e negli annunci, che il traduttore
	 * non traduce in tempo o non traduce affatto. Senza traduttore è la lingua della pagina, cioè quella del sito.
	 * M4b: un form ripreso da una bozza in un'altra lingua porta `lang` sul contenitore, che vale prima del documento.
	 *
	 * @return {string}
	 */
	function pageLocale() {
		var own  = document.querySelector( '[data-logicoo-form][lang]' );
		var lang = String( ( own || document.documentElement ).getAttribute( 'lang' ) || '' ).trim();

		try {
			if ( lang && Intl.DateTimeFormat.supportedLocalesOf( [ lang ] ).length ) {
				return lang;
			}
		} catch ( e ) {
			// Codice di lingua non valido: si usa quello del sito.
		}

		return site.locale || '';
	}

	function formatter( options ) {
		try {
			return new Intl.DateTimeFormat( pageLocale() || undefined, Object.assign( { timeZone: 'UTC' }, options ) );
		} catch ( e ) {
			return new Intl.DateTimeFormat( 'en', Object.assign( { timeZone: 'UTC' }, options ) );
		}
	}

	var names = null;
	var namesLocale = null;

	function localNames() {
		if ( names && namesLocale === pageLocale() ) {
			return names;
		}

		namesLocale = pageLocale();

		var short = formatter( { weekday: 'short' } );
		var long = formatter( { weekday: 'long' } );

		names = {
			month: formatter( { month: 'long', year: 'numeric' } ),
			full: formatter( { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } ),
			weekdayShort: [],
			weekdayLong: []
		};

		// 4 gennaio 1970 era una domenica.
		for ( var i = 0; i < 7; i++ ) {
			var date = new Date( Date.UTC( 1970, 0, 4 + i ) );

			names.weekdayShort.push( short.format( date ) );
			names.weekdayLong.push( long.format( date ) );
		}

		return names;
	}

	// ---- Interfaccia ----------------------------------------------------------------------------------------------

	// Etichette da `Intl` e da stringhe tradotte, scritte in un attributo: sempre con l'escape.
	function escAttr( text ) {
		return String( text ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' );
	}

	function emit( input, type ) {
		var event;

		try {
			event = new Event( type, { bubbles: true } );
		} catch ( e ) {
			event = document.createEvent( 'Event' );
			event.initEvent( type, true, true );
		}

		input.dispatchEvent( event );
	}

	function Picker( input, field ) {
		this.input = input;
		this.field = field;
		this.config = field.calendar || {};
		this.format = field.date_format || 'd/m/Y';
		this.wrapper = input.closest( '.logicoo-form-date-calendar' );
		this.button = this.wrapper ? this.wrapper.querySelector( '[data-logicoo-form-date-button]' ) : null;
		this.startOfWeek = +site.startOfWeek || 0;
		this.dialog = null;
		this.focusIso = '';
		this.rangeStart = '';
		this.months = {};
		this.id = 'logicoo-form-calendar-' + ( ++counter );

		if ( ! this.button ) {
			return;
		}

		var label = ( this.button.textContent || '' ).trim();
		var fieldLabel = this.fieldLabel();

		// Nome visibile per primo (WCAG 2.5.3), poi il campo: più campi Data nella stessa pagina restano distinti.
		this.button.setAttribute( 'aria-label', label + ( fieldLabel ? ', ' + fieldLabel : '' ) );
		this.button.setAttribute( 'aria-haspopup', 'dialog' );
		this.button.setAttribute( 'aria-expanded', 'false' );
		this.button.hidden = false;

		this.live = document.createElement( 'span' );
		this.live.className = 'logicoo-form-visually-hidden';
		this.live.setAttribute( 'aria-live', 'polite' );
		this.wrapper.appendChild( this.live );

		this.button.addEventListener( 'click', this.toggle.bind( this ) );
		this.onOutside = this.onOutside.bind( this );
	}

	/**
	 * M3c — nome del campo come lo vede il visitatore: il testo dell'etichetta nel documento (tradotto anche da un
	 * traduttore nel browser), senza l'asterisco dell'obbligatorio; quello della configurazione se manca.
	 *
	 * @return {string}
	 */
	Picker.prototype.fieldLabel = function () {
		var labelEl = this.input && this.input.labels && this.input.labels[ 0 ];
		var text = '';

		if ( labelEl ) {
			var copy = labelEl.cloneNode( true );

			Array.prototype.forEach.call( copy.querySelectorAll( '.logicoo-form-required-mark, [aria-hidden="true"]' ), function ( el ) {
				el.parentNode.removeChild( el );
			} );
			text = copy.textContent.replace( /\s+/g, ' ' ).trim();
		}

		return text || String( this.field.label || '' );
	};

	Picker.prototype.now = function () {
		return siteNow( site.timezone );
	};

	Picker.prototype.window = function () {
		return windowOf( this.config, this.now() );
	};

	Picker.prototype.announce = function ( text ) {
		var live = this.live;

		live.textContent = '';
		// M3c — annunci composti da testi della pagina e date nella lingua del documento: già tradotti.
		if ( LFF.keepTranslated ) {
			LFF.keepTranslated( live, true );
		}

		// Testo cambiato dopo lo svuotamento: lo stesso messaggio due volte di seguito si annuncia comunque.
		setTimeout( function () {
			live.textContent = text;
		}, 50 );
	};

	Picker.prototype.toggle = function () {
		if ( this.dialog && ! this.dialog.hidden ) {
			this.close( true );
		} else {
			this.open();
		}
	};

	Picker.prototype.initialIso = function () {
		var win = this.window();
		var value = this.input.value;
		var iso = this.config.range ? ( splitRange( value ) ? toIso( splitRange( value )[ 0 ], this.format ) : '' ) : toIso( value, this.format );

		if ( iso ) {
			return iso;
		}

		iso = win.start || this.now().date;

		return win.end && iso > win.end ? win.end : iso;
	};

	Picker.prototype.build = function () {
		var self = this;
		var dialog = document.createElement( 'div' );
		var title = this.config.range ? i18n.calendarDialogRange : i18n.calendarDialog;

		dialog.className = 'logicoo-form-calendar';
		dialog.id = this.id;
		dialog.hidden = true;
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'aria-modal', 'true' );
		var fieldLabel = this.fieldLabel();

		dialog.setAttribute( 'aria-label', ( title || '' ) + ( fieldLabel ? ': ' + fieldLabel : '' ) );
		dialog.setAttribute( 'aria-describedby', this.id + '-help' );

		dialog.innerHTML =
			'<div class="logicoo-form-calendar__header">' +
				'<button type="button" class="logicoo-form-calendar__nav" data-nav="-1"><span aria-hidden="true">‹</span></button>' +
				'<span class="logicoo-form-calendar__title" id="' + this.id + '-title" aria-live="polite"></span>' +
				'<button type="button" class="logicoo-form-calendar__nav" data-nav="1"><span aria-hidden="true">›</span></button>' +
			'</div>' +
			'<table class="logicoo-form-calendar__grid" role="grid" aria-labelledby="' + this.id + '-title"><thead><tr></tr></thead><tbody></tbody></table>' +
			'<p class="logicoo-form-calendar__help" id="' + this.id + '-help"></p>' +
			'<div class="logicoo-form-calendar__footer"><button type="button" class="logicoo-form-calendar__close" data-close></button></div>';

		dialog.querySelector( '[data-nav="-1"]' ).setAttribute( 'aria-label', i18n.calendarPrevMonth || 'Previous month' );
		dialog.querySelector( '[data-nav="1"]' ).setAttribute( 'aria-label', i18n.calendarNextMonth || 'Next month' );
		dialog.querySelector( '[data-close]' ).textContent = i18n.calendarClose || 'Close';
		dialog.querySelector( '.logicoo-form-calendar__help' ).textContent = i18n.calendarHelp || '';

		var headRow = dialog.querySelector( 'thead tr' );
		var local = localNames();

		for ( var i = 0; i < 7; i++ ) {
			var day = ( this.startOfWeek + i ) % 7;
			var th = document.createElement( 'th' );

			th.scope = 'col';
			th.abbr = local.weekdayLong[ day ];
			th.textContent = local.weekdayShort[ day ];
			headRow.appendChild( th );
		}

		dialog.addEventListener( 'click', function ( event ) {
			var nav = event.target.closest( '[data-nav]' );

			if ( nav ) {
				if ( 'true' !== nav.getAttribute( 'aria-disabled' ) ) {
					self.focusIso = addMonths( self.focusIso, +nav.getAttribute( 'data-nav' ) );
					self.render( false );
				}

				return;
			}

			if ( event.target.closest( '[data-close]' ) ) {
				self.close( true );
				return;
			}

			var cell = event.target.closest( '[data-iso]' );

			if ( cell ) {
				self.choose( cell.getAttribute( 'data-iso' ) );
			}
		} );

		dialog.addEventListener( 'keydown', this.onKey.bind( this ) );

		this.wrapper.appendChild( dialog );
		this.button.setAttribute( 'aria-controls', this.id );
		this.dialog = dialog;
	};

	Picker.prototype.render = function ( moveFocus ) {
		var win = this.window();
		var today = this.now().date;
		var local = localNames();
		var tbody = this.dialog.querySelector( 'tbody' );
		var values = this.selectedRange();
		var html = '';
		var self = this;

		this.dialog.querySelector( '.logicoo-form-calendar__title' ).textContent = local.month.format( utc( this.focusIso ) );

		monthMatrix( this.focusIso, this.startOfWeek ).forEach( function ( week ) {
			html += '<tr>';

			week.forEach( function ( iso ) {
				if ( ! iso ) {
					html += '<td></td>';
					return;
				}

				var reason = dayReason( iso, self.config, win, false );
				var selected = values.start && iso >= values.start && iso <= ( values.end || values.start );
				var label = local.full.format( utc( iso ) ) +
					( iso === today ? ', ' + ( i18n.calendarToday || 'today' ) : '' ) +
					( selected ? ', ' + ( i18n.calendarSelected || 'selected' ) : '' ) +
					( reason ? ', ' + ( 'full' === reason ? ( i18n.calendarFullyBooked || 'fully booked' ) : ( i18n.calendarNotAvailable || 'not available' ) ) : '' );
				var classes = 'logicoo-form-calendar__day' +
					( reason ? ' is-unavailable' : '' ) +
					( selected ? ' is-selected' : '' ) +
					( iso === today ? ' is-today' : '' );

				// Il fuoco va sulla cella stessa, come nel date picker APG: su una cella di una griglia NVDA e JAWS
				// passano da soli alla modalità focus e lasciano le frecce al calendario (con un pulsante dentro la
				// cella restano in modalità navigazione e le frecce muovono il loro cursore, prova NVDA del 2026-11-16).
				html += '<td role="gridcell" class="logicoo-form-calendar__cell" data-iso="' + iso + '" tabindex="' + ( iso === self.focusIso ? '0' : '-1' ) + '"' +
					' aria-label="' + escAttr( label ) + '"' +
					// Solo sui giorni scelti: con "false" su tutti NVDA ripete "non selezionato" a ogni freccia.
					( selected ? ' aria-selected="true"' : '' ) +
					( reason ? ' aria-disabled="true"' : '' ) +
					( iso === today ? ' aria-current="date"' : '' ) + '>' +
					'<span class="' + classes + '">' + +iso.slice( 8 ) + '</span></td>';
			} );

			html += '</tr>';
		} );

		tbody.innerHTML = html;

		// Mesi interamente fuori dalla finestra: frecce del titolo disattivate, ma sempre raggiungibili.
		var first = this.focusIso.slice( 0, 8 ) + '01';
		var prev = this.dialog.querySelector( '[data-nav="-1"]' );
		var next = this.dialog.querySelector( '[data-nav="1"]' );

		prev.setAttribute( 'aria-disabled', win.start && addDays( first, -1 ) < win.start ? 'true' : 'false' );
		next.setAttribute( 'aria-disabled', win.end && addMonths( first, 1 ) > win.end ? 'true' : 'false' );

		if ( moveFocus ) {
			this.focusDay();
		}

		this.loadMonth( this.focusIso.slice( 0, 7 ) );
	};

	/**
	 * BK-009: giorni esauriti del mese, chiesti al server una volta per apertura del calendario. All'arrivo il mese si
	 * ridisegna; il fuoco resta sul giorno attivo se era nella griglia.
	 *
	 * @param {string} month Mese `aaaa-mm`.
	 * @return {void}
	 */
	Picker.prototype.loadMonth = function ( month ) {
		var root = this.input.closest( '[data-form-id]' );
		var self = this;

		if ( ! this.field.availability || ! root || ! data.ajaxUrl || ! data.availabilityAction || this.months[ month ] || 'function' !== typeof window.fetch ) {
			return;
		}

		this.months[ month ] = true;

		var url = data.ajaxUrl + ( -1 === data.ajaxUrl.indexOf( '?' ) ? '?' : '&' ) + 'action=' + encodeURIComponent( data.availabilityAction ) +
			'&form_id=' + encodeURIComponent( root.getAttribute( 'data-form-id' ) ) + '&field=' + encodeURIComponent( this.field.id ) + '&month=' + encodeURIComponent( month );

		window.fetch( url, { credentials: 'same-origin', cache: 'no-store' } ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} ).then( function ( json ) {
			if ( ! json || ! json.success || ! json.data || ! Array.isArray( json.data.full ) ) {
				return;
			}

			self.config.full_days = self.config.full_days || {};

			// I giorni del mese ricevuto sostituiscono quelli vecchi (un posto liberato torna sceglibile).
			Object.keys( self.config.full_days ).forEach( function ( iso ) {
				if ( iso.slice( 0, 7 ) === month ) {
					delete self.config.full_days[ iso ];
				}
			} );

			json.data.full.forEach( function ( iso ) {
				if ( /^\d{4}-\d{2}-\d{2}$/.test( iso ) ) {
					self.config.full_days[ iso ] = true;
				}
			} );

			if ( self.dialog && ! self.dialog.hidden && self.focusIso.slice( 0, 7 ) === month ) {
				self.render( self.dialog.contains( document.activeElement ) && document.activeElement.hasAttribute( 'data-iso' ) );
			}
		} ).catch( function () {
			// Senza risposta il calendario resta com'è: il server rifiuta comunque un giorno esaurito all'invio.
		} );
	};

	Picker.prototype.focusDay = function () {
		var cell = this.dialog.querySelector( '[data-iso="' + this.focusIso + '"]' );

		if ( cell ) {
			cell.focus();
		}
	};

	Picker.prototype.selectedRange = function () {
		if ( this.rangeStart ) {
			return { start: this.rangeStart, end: '' };
		}

		if ( ! this.config.range ) {
			return { start: toIso( this.input.value, this.format ), end: '' };
		}

		var parts = splitRange( this.input.value );

		return parts ? { start: toIso( parts[ 0 ], this.format ), end: toIso( parts[ 1 ], this.format ) } : { start: '', end: '' };
	};

	Picker.prototype.open = function () {
		if ( ! this.dialog ) {
			this.build();
		}

		this.rangeStart = '';
		this.months = {};
		this.focusIso = this.initialIso();
		this.dialog.hidden = false;
		this.button.setAttribute( 'aria-expanded', 'true' );
		this.render( true );
		document.addEventListener( 'mousedown', this.onOutside, true );
		document.addEventListener( 'touchstart', this.onOutside, true );
	};

	Picker.prototype.close = function ( returnFocus ) {
		if ( ! this.dialog || this.dialog.hidden ) {
			return;
		}

		this.dialog.hidden = true;
		this.rangeStart = '';
		this.button.setAttribute( 'aria-expanded', 'false' );
		document.removeEventListener( 'mousedown', this.onOutside, true );
		document.removeEventListener( 'touchstart', this.onOutside, true );

		if ( returnFocus ) {
			this.button.focus();
		}
	};

	Picker.prototype.onOutside = function ( event ) {
		if ( ! this.wrapper.contains( event.target ) ) {
			this.close( false );
		}
	};

	Picker.prototype.choose = function ( iso ) {
		var win = this.window();
		var reason = dayReason( iso, this.config, win, false );
		var unitNights = 'nights' === this.config.range_unit;

		this.focusIso = iso;

		// Il giorno di uscita può cadere in un giorno escluso solo se il gestore lo permette (BK-008).
		if ( reason && ! ( this.config.range && this.rangeStart && iso > this.rangeStart && this.config.checkout && unitNights && 'before' !== reason && 'after' !== reason ) ) {
			this.render( true );
			this.announce( reasonMessage( this.config.messages || {}, reason, iso, this.config, win, this.format, false ) );
			return;
		}

		if ( ! this.config.range ) {
			this.input.value = display( iso, this.format );
			this.commit();
			this.announce( chosenText( i18n.calendarChosenLabel, local( iso ) ) );
			return;
		}

		if ( ! this.rangeStart || iso < this.rangeStart || ( unitNights && iso === this.rangeStart ) ) {
			this.rangeStart = iso;
			this.render( true );
			this.announce( chosenText( i18n.calendarStartLabel, local( iso ) ) + ' ' + ( i18n.calendarChooseEnd || '' ) );
			return;
		}

		var start = this.rangeStart;

		this.input.value = display( start, this.format ) + SEPARATOR + display( iso, this.format );
		this.commit();

		var error = check( this.input.value, this.config, this.format, this.now() );

		this.announce( error || chosenText( i18n.calendarRangeLabel, local( start ) + ' – ' + local( iso ) ) );
	};

	function local( iso ) {
		return localNames().full.format( utc( iso ) );
	}

	/**
	 * M3c — parte fissa (dal catalogo della pagina, già tradotta) seguita dal valore: nessuna parte variabile dentro la
	 * frase da tradurre.
	 *
	 * @param {string} label Parte fissa ("Chosen date:").
	 * @param {string} value Data o intervallo.
	 * @return {string}
	 */
	function chosenText( label, value ) {
		return ( label ? String( label ).trim() + ' ' : '' ) + value + '.';
	}

	Picker.prototype.commit = function () {
		this.close( true );
		emit( this.input, 'input' );
		emit( this.input, 'change' );
	};

	Picker.prototype.onKey = function ( event ) {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			event.stopPropagation();
			this.close( true );
			return;
		}

		if ( 'Tab' === event.key ) {
			this.trapTab( event );
			return;
		}

		var cell = event.target.closest( '[data-iso]' );

		if ( ! cell ) {
			return;
		}

		if ( 'Enter' === event.key || ' ' === event.key ) {
			event.preventDefault();
			this.choose( cell.getAttribute( 'data-iso' ) );
			return;
		}

		var target = keyTarget( event.key, cell.getAttribute( 'data-iso' ), event.shiftKey, this.startOfWeek );

		if ( ! target ) {
			return;
		}

		event.preventDefault();

		var sameMonth = target.slice( 0, 7 ) === this.focusIso.slice( 0, 7 );

		this.focusIso = target;

		if ( sameMonth ) {
			this.dialog.querySelectorAll( '[data-iso]' ).forEach( function ( cell ) {
				cell.setAttribute( 'tabindex', cell.getAttribute( 'data-iso' ) === target ? '0' : '-1' );
			} );
			this.focusDay();
		} else {
			this.render( true );
		}
	};

	/** La tastiera resta nel dialogo (modale) ma non è mai intrappolata: Esc chiude sempre (BK-011). */
	Picker.prototype.trapTab = function ( event ) {
		// Frecce del mese, giorno attivo della griglia (unico con tabindex 0) e "Close", nell'ordine del documento.
		var focusable = this.dialog.querySelectorAll( 'button, [data-iso][tabindex="0"]' );
		var first = focusable[ 0 ];
		var last = focusable[ focusable.length - 1 ];

		if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	};

	function attach( input, field ) {
		if ( ! field || ! field.calendar || input.logicooFormCalendar ) {
			return;
		}

		input.logicooFormCalendar = new Picker( input, field );
	}

	/** Testo per `setCustomValidity()`: dal catalogo nella pagina (VE-012), con il ripiego dei modelli. */
	function validity( input, field ) {
		var outcome = result( input.value, field.calendar || {}, field.date_format || 'd/m/Y', siteNow( site.timezone ) );

		if ( ! outcome.key ) {
			return '';
		}

		return ( LFF.ErrorTexts && LFF.ErrorTexts.text( input, outcome.code ) ) || outcome.message;
	}

	LFF.DateCalendar = {
		attach: attach,
		validity: validity,
		// Logica pura, esposta per i test (`tests/js/date-calendar.test.js`).
		logic: {
			chosenText: chosenText,
			pageLocale: pageLocale,
			toIso: toIso,
			display: display,
			addDays: addDays,
			addMonths: addMonths,
			splitRange: splitRange,
			siteNow: siteNow,
			windowOf: windowOf,
			dayReason: dayReason,
			check: check,
			result: result,
			monthMatrix: monthMatrix,
			keyTarget: keyTarget
		}
	};
} )( window.LogicooFormFrontend );
