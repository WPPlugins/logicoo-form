/**
 * Formulario frontend — anteprima dal vivo del campo Totale (porting JS di
 * Calculation\TotalCalculator, LF-005).
 *
 * Stesso contratto dati di `Calculation\TotalCalculator` (`source_fields` con
 * `field_id`/`quantity_field_id` opzionale) e stessa logica, come
 * `Conditions\ConditionEvaluator`/`conditions.js` (nessun modo pratico di
 * condividere codice eseguibile tra i due lati in un plugin WordPress
 * classico, docs/ARCHITECTURE.md §11.4): i vettori condivisi di
 * `tests/fixtures/parity/` verificano che PHP e JS diano gli stessi
 * risultati (M-06). Solo un'**anteprima**: il valore
 * realmente salvato è sempre ricalcolato server-side alla submission
 * (`Fields\TotalField::sanitize_value()`), ignorando qualunque cosa
 * quest'anteprima abbia mostrato — un'anteprima disallineata (bug qui, o
 * `source_fields` che referenzia un campo poi reso nascosto in un modo che
 * questo modulo non prevede) non può mai produrre un'entry con un totale
 * falsificato.
 *
 * Nessuna dipendenza da altri moduli eccetto `LFF.Conditions` (riuso diretto
 * di `isFieldVisible()` per LF-006 — stessa istanza logica già usata da
 * `form-core.js` per mostrare/nascondere i campi, nessun secondo concetto di
 * visibilità).
 *
 * `sum_all`: mirror del ramo omonimo in `Calculation\TotalCalculator::compute()` — se
 * attivo, ignora `source_fields` e somma ogni campo Radio/Checkbox/Select
 * del form, mai un moltiplicatore Quantità in questa modalità.
 *
 * `computeQuantity()`: mirror di
 * `Calculation\TotalQuantityCalculator::compute()`, per il campo "Totale
 * quantità" — stesso contratto `source_fields`/`sum_all`, ma i campi
 * sorgente sono direttamente campi Quantità (nessuna opzione/moltiplicatore
 * da risolvere).
 *
 * **Prezzo a scaglioni di quantità per opzione (SC-001 – SC-007,
 * docs/ARCHITECTURE.md §15.5)**: `resolveTieredOption()` è il mirror esatto
 * di `Calculation\TieredPricingResolver::resolve()` — stesso principio "due
 * implementazioni separate, un solo contratto dati" già per
 * `TotalCalculator`/`ConditionEvaluator`. `sumSelectedOptionValues()` separa
 * `fixedSum`/`tieredSum` come la sua controparte PHP (§15.3): un'opzione
 * a scaglioni non viene mai moltiplicata di nuovo dal moltiplicatore
 * generico in `compute()`. Solo un'**anteprima**, come il resto di questo
 * modulo (LF-005): il blocco realmente autorevole per `tier_overflow: 'block'`
 * resta `Fields\TotalField::validate()` server-side — questo modulo espone
 * `resolveTieredOption()`/`resolveQuantityValue()` anche a `form-core.js`,
 * che li usa per un blocco lato client di comodità (§15.5), mai l'unico
 * blocco reale.
 */
window.LogicooFormFrontend = window.LogicooFormFrontend || {};

( function ( LFF, data ) {
	'use strict';

	var numberFormat = ( data && data.numberFormat ) || {};
	var decimalPoint = numberFormat.decimalPoint || '.';
	var thousandsSep = numberFormat.thousandsSep || ',';

	/**
	 * Mirror di `Calculation\TieredPricingResolver::resolve()` (§15.3/§15.5).
	 * Ritorna `null`, mai `0`, quando l'opzione non contribuisce per
	 * costruzione (overflow bloccante, prezzo di fascia assente) — stessa
	 * distinzione esplicita di LF-002 tra "nessun valore" e "valore zero".
	 *
	 * @param {Object} option   Opzione normalizzata, con `tiers`/`tier_calc_mode`/`tier_overflow`.
	 * @param {number} quantity Quantità sottomessa per il campo Quantità collegato.
	 * @return {number|null}
	 */
	function resolveTieredOption( option, quantity ) {
		var tiers = Array.isArray( option.tiers ) ? option.tiers : [];

		if ( ! tiers.length ) {
			return null;
		}

		var calcMode  = option.tier_calc_mode || 'unit';
		var overflow  = option.tier_overflow || 'block';
		var lastIndex = tiers.length - 1;

		if ( quantity > tiers[ lastIndex ].max ) {
			return 'extend' === overflow ? priceForReachedTier( tiers, lastIndex, quantity, calcMode ) : null;
		}

		if ( quantity < tiers[ 0 ].min ) {
			return 'extend' === overflow ? priceBelowFirstTier( tiers[ 0 ], quantity, calcMode ) : null;
		}

		for ( var i = 0; i < tiers.length; i++ ) {
			if ( quantity >= tiers[ i ].min && quantity <= tiers[ i ].max ) {
				return priceForReachedTier( tiers, i, quantity, calcMode );
			}
		}

		return null;
	}

	/**
	 * @param {Object[]} tiers        Tutte le fasce, ordinate per `min` crescente.
	 * @param {number}   reachedIndex Indice della fascia raggiunta (o dell'ultima, se estesa oltre il proprio `max`).
	 * @param {number}   quantity     Quantità sottomessa.
	 * @param {string}   calcMode     `'unit'`|`'progressive'`|`'package'`.
	 * @return {number|null}
	 */
	function priceForReachedTier( tiers, reachedIndex, quantity, calcMode ) {
		var price = parseFloat( tiers[ reachedIndex ].price );

		if ( isNaN( price ) ) {
			return null;
		}

		if ( 'package' === calcMode ) {
			return price;
		}

		if ( 'progressive' === calcMode ) {
			var total = 0;

			for ( var i = 0; i <= reachedIndex; i++ ) {
				var tierPrice = parseFloat( tiers[ i ].price );

				if ( isNaN( tierPrice ) ) {
					continue;
				}

				var upper = i === reachedIndex ? quantity : tiers[ i ].max;
				total += ( upper - tiers[ i ].min + 1 ) * tierPrice;
			}

			return total;
		}

		// 'unit', e qualunque valore non riconosciuto — stesso fallback di
		// `TieredPricingResolver::price_for_reached_tier()`.
		return price * quantity;
	}

	/**
	 * Quantità sotto il `min` della prima fascia, con `tier_overflow: 'extend'`
	 * — stesso principio di `TieredPricingResolver::price_below_first_tier()`.
	 *
	 * @param {Object} firstTier Prima fascia (indice 0).
	 * @param {number} quantity  Quantità sottomessa.
	 * @param {string} calcMode  `'unit'`|`'progressive'`|`'package'`.
	 * @return {number|null}
	 */
	function priceBelowFirstTier( firstTier, quantity, calcMode ) {
		var price = parseFloat( firstTier.price );

		if ( isNaN( price ) ) {
			return null;
		}

		return 'package' === calcMode ? price : price * quantity;
	}

	/**
	 * @param {Object} sourceField    Configurazione del campo sorgente (con `options`, già in forma canonica `{label, value}` — normalizzata server-side, mai una stringa legacy qui).
	 * @param {*}      submittedValue Valore corrente letto dal DOM (stringa singola o array).
	 * @param {number|null} quantity  Quantità già risolta del campo Quantità collegato alla riga, o `null` se nessuna collegata (o modalità `sum_all`) — un'opzione a scaglioni senza quantità non contribuisce (SC-005).
	 * @return {{fixedSum: number, tieredSum: number}}
	 */
	function sumSelectedOptionValues( sourceField, submittedValue, quantity ) {
		var selected = Array.isArray( submittedValue )
			? submittedValue.map( function ( item ) { return String( item ); } )
			: [ String( null === submittedValue || undefined === submittedValue ? '' : submittedValue ) ];

		var options   = Array.isArray( sourceField.options ) ? sourceField.options : [];
		var fixedSum  = 0;
		var tieredSum = 0;

		options.forEach( function ( option ) {
			if ( -1 === selected.indexOf( String( option.label ) ) ) {
				return;
			}

			if ( 'tiered' === option.pricing_mode ) {
				if ( null !== quantity ) {
					var resolved = resolveTieredOption( option, quantity );
					tieredSum += null === resolved ? 0 : resolved;
				}

				return;
			}

			if ( null === option.value || undefined === option.value || '' === option.value ) {
				return;
			}

			var num = parseFloat( option.value );
			fixedSum += isNaN( num ) ? 0 : num;
		} );

		return { fixedSum: fixedSum, tieredSum: tieredSum };
	}

	/**
	 * Stesso principio di `QuantityField::sanitize_value()` (`(int) $raw_value`
	 * lato PHP) — nessun moltiplicatore (`1`, somma diretta invariata) se il
	 * riferimento è assente o non punta realmente a un campo `quantity`
	 * (tollerato, coerente con `TotalCalculator::quantity_multiplier()`).
	 *
	 * @param {Object|undefined} quantityField Configurazione del campo Quantità associato.
	 * @param {*}                rawValue      Valore corrente letto dal DOM.
	 * @return {number}
	 */
	function quantityMultiplier( quantityField, rawValue ) {
		if ( ! quantityField || 'quantity' !== quantityField.type ) {
			return 1;
		}

		return toQuantity( rawValue );
	}

	/**
	 * Mirror di `Fields\QuantityField::sanitize_value()` (M-06): numero secondo `LFF.Numbers.parse()`,
	 * parte intera; un valore non numerico (anche `1e1` o `10 kg`) vale 0.
	 *
	 * @param {*} rawValue Valore corrente letto dal DOM.
	 * @return {number}
	 */
	function toQuantity( rawValue ) {
		var num = LFF.Numbers.parse( rawValue );

		return null === num ? 0 : Math.trunc( num );
	}

	/**
	 * Mirror di `RepeaterExpander::row_count()`: lista di righe o numero (vuoto con 0 righe).
	 *
	 * @param {*} value Valore del gruppo.
	 * @return {number}
	 */
	function rowCount( value ) {
		if ( Array.isArray( value ) ) {
			return value.length;
		}

		return Math.max( 0, parseInt( value, 10 ) || 0 );
	}

	/**
	 * Subtotale di una riga (RP-014, mirror di `TotalCalculator::compute_row_subtotal()`) sulla forma espansa.
	 *
	 * @param {Object}        group           Configurazione del gruppo (`subtotal_quantity_field_id`).
	 * @param {Object}        fieldsById      Campi in forma espansa, indicizzati per id.
	 * @param {Object}        submittedValues Valori correnti.
	 * @param {number|string} rowKey          Chiave della riga.
	 * @return {number}
	 */
	function computeRowSubtotal( group, fieldsById, submittedValues, rowKey ) {
		var multiplierId  = String( group.subtotal_quantity_field_id || '' );
		var multiplier    = null;
		var quantityValue = null;
		var total         = 0;

		multiplierId = '' !== multiplierId ? multiplierId + '__r' + String( rowKey ) : '';
		multiplier   = '' !== multiplierId ? fieldsById[ multiplierId ] || null : null;

		if ( multiplier && ( 'quantity' !== multiplier.type || multiplier.own_priced ) ) {
			multiplier = null;
		}

		if ( multiplier ) {
			quantityValue = resolveQuantityValue( multiplier, submittedValues[ multiplierId ] );
		}

		Object.keys( fieldsById ).forEach( function ( fieldId ) {
			var field = fieldsById[ fieldId ];

			if ( String( group.id ) !== String( field._lf_parent || '' ) || String( rowKey ) !== String( field._lf_row ) ) {
				return;
			}

			if ( -1 === [ 'radio', 'checkbox', 'select', 'quantity' ].indexOf( field.type ) || ! LFF.Conditions.isFieldVisible( field, fieldsById, submittedValues ) ) {
				return;
			}

			if ( 'quantity' === field.type ) {
				if ( field.pricing ) {
					var own = resolveOwnPrice( field.pricing, toQuantity( submittedValues[ fieldId ] ) );

					total += null === own ? 0 : own;
				}

				return;
			}

			var result = sumSelectedOptionValues( field, submittedValues[ fieldId ], quantityValue );

			total += ( null !== quantityValue ? result.fixedSum * quantityValue : result.fixedSum ) + result.tieredSum;
		} );

		return total;
	}

	/**
	 * Mirror di `TotalCalculator::resolve_quantity_value()` (§15.3) — a
	 * differenza di `quantityMultiplier()` (che ritorna `1` come "nessun
	 * effetto" quando il riferimento è assente/non valido), qui `null`
	 * significa "nessuna quantità con cui risolvere una fascia", usato sia da
	 * `compute()` sia dal blocco lato client in `form-core.js` (§15.5).
	 *
	 * @param {Object|undefined} quantityField Configurazione del campo Quantità associato.
	 * @param {*}                rawValue      Valore corrente letto dal DOM.
	 * @return {number|null}
	 */
	function resolveQuantityValue( quantityField, rawValue ) {
		if ( ! quantityField || 'quantity' !== quantityField.type ) {
			return null;
		}

		return toQuantity( rawValue );
	}

	/**
	 * Mirror di `QuantityField::price_for_quantity()` (QP-001/QP-002) —
	 * `pricing` è la configurazione già normalizzata server-side
	 * (`QuantityField::pricing_config()`, emessa da `FormRenderer`).
	 *
	 * @param {Object} pricing  `{mode: 'fixed', unit_price}` o `{mode: 'tiered', tiers, tier_calc_mode, tier_overflow}`.
	 * @param {number} quantity Quantità intera corrente.
	 * @return {number|null} `null` se non risolvibile (overflow bloccante, prezzo di fascia assente).
	 */
	function resolveOwnPrice( pricing, quantity ) {
		if ( ! pricing || 'object' !== typeof pricing ) {
			return null;
		}

		if ( 'fixed' === pricing.mode ) {
			var unit = parseFloat( pricing.unit_price );

			return isNaN( unit ) ? null : unit * quantity;
		}

		return 'tiered' === pricing.mode ? resolveTieredOption( pricing, quantity ) : null;
	}

	/**
	 * RP-019 — campi di base con valori in forma espansa (un addon che passa `data-lf-fields`): stessa espansione di
	 * `RepeaterExpander::ensure_expanded()`. Il form stesso passa già la configurazione espansa.
	 *
	 * @param {Object} field           Campo che chiede il calcolo.
	 * @param {Object} fieldsById      Campi indicizzati per id.
	 * @param {Object} submittedValues Valori per id.
	 * @return {Array} `[ field, fieldsById, submittedValues ]`.
	 */
	function ensureExpanded( field, fieldsById, submittedValues ) {
		if ( ! LFF.RepeaterExpand ) {
			return [ field, fieldsById, submittedValues ];
		}

		var ready = LFF.RepeaterExpand.ensureExpanded( field, fieldsById, submittedValues );
		// RP-010 — le righe vuote oltre il minimo non contano, come nel ricalcolo del server.
		var kept  = LFF.RepeaterExpand.withoutEmptyRows( ready[ 1 ], submittedValues );

		return [ ready[ 0 ], kept[ 0 ], kept[ 1 ] ];
	}

	/**
	 * @param {Object} totalField       Configurazione del campo Totale (con `source_fields`).
	 * @param {Object} fieldsById       Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object} submittedValues  Valori correnti, indicizzati per id di campo.
	 * @return {number}
	 */
	function compute( totalField, fieldsById, submittedValues ) {
		var total = 0;
		var ready = ensureExpanded( totalField, fieldsById, submittedValues );

		totalField      = ready[ 0 ];
		fieldsById      = ready[ 1 ];
		submittedValues = ready[ 2 ];

		if ( totalField.sum_all ) {
			Object.keys( fieldsById ).forEach( function ( sourceId ) {
				var sourceField = fieldsById[ sourceId ];

				if ( ! sourceField || -1 === [ 'radio', 'checkbox', 'select' ].indexOf( sourceField.type ) ) {
					return;
				}

				if ( ! LFF.Conditions.isFieldVisible( sourceField, fieldsById, submittedValues ) ) {
					return;
				}

				// `sum_all` non passa mai una quantità (SC-005/§15.7): un'opzione
				// a scaglioni incontrata qui non contribuisce mai (`tieredSum`
				// resta sempre `0` per costruzione).
				total += sumSelectedOptionValues( sourceField, submittedValues[ sourceId ], null ).fixedSum;
			} );

			return total;
		}

		var sourceFields = Array.isArray( totalField.source_fields ) ? totalField.source_fields : [];

		sourceFields.forEach( function ( source ) {
			if ( ! source || 'object' !== typeof source ) {
				return;
			}

			var sourceId    = String( source.field_id || '' );
			var sourceField = fieldsById[ sourceId ];

			if ( '' === sourceId || ! sourceField || 'total' === sourceField.type ) {
				return;
			}

			if ( ! LFF.Conditions.isFieldVisible( sourceField, fieldsById, submittedValues ) ) {
				return;
			}

			// QP-003: Quantità con prezzo proprio come riga sorgente (mirror di `TotalCalculator::compute()`).
			if ( 'quantity' === sourceField.type ) {
				if ( sourceField.pricing ) {
					var own    = resolveOwnPrice( sourceField.pricing, toQuantity( submittedValues[ sourceId ] ) );

					total += null === own ? 0 : own;
				}

				return;
			}

			var quantityId    = String( source.quantity_field_id || '' );
			var quantityField = '' !== quantityId ? fieldsById[ quantityId ] : null;

			// RP-013 — un gruppo come moltiplicatore vale il numero di righe (mirror di `TotalCalculator::compute()`).
			if ( quantityField && 'repeater' === quantityField.type ) {
				var rows      = LFF.Conditions.isFieldVisible( quantityField, fieldsById, submittedValues ) ? rowCount( submittedValues[ quantityId ] ) : 0;
				var rowResult = sumSelectedOptionValues( sourceField, submittedValues[ sourceId ], rows );

				total += rowResult.fixedSum * rows + rowResult.tieredSum;

				return;
			}

			if ( quantityField && quantityField.own_priced ) {
				quantityId    = '';
				quantityField = null;
			}

			var quantityValue = '' !== quantityId ? resolveQuantityValue( quantityField, submittedValues[ quantityId ] ) : null;

			var result = sumSelectedOptionValues( sourceField, submittedValues[ sourceId ], quantityValue );
			var sum    = result.fixedSum;

			if ( '' !== quantityId ) {
				sum *= quantityMultiplier( quantityField, submittedValues[ quantityId ] );
			}

			total += sum + result.tieredSum;
		} );

		return total;
	}

	/**
	 * Mirror di `Calculation\TotalQuantityCalculator::compute()` — a differenza di
	 * `compute()` sopra, qui i campi sorgente sono direttamente campi
	 * Quantità (nessuna opzione/moltiplicatore): il valore da sommare è il
	 * campo stesso, letto dal DOM.
	 *
	 * @param {Object} totalQuantityField Configurazione del campo Totale quantità (con `source_fields`/`sum_all`).
	 * @param {Object} fieldsById         Tutti i campi di primo livello, indicizzati per id.
	 * @param {Object} submittedValues    Valori correnti, indicizzati per id di campo.
	 * @return {number}
	 */
	function computeQuantity( totalQuantityField, fieldsById, submittedValues ) {
		var total = 0;
		var ready = ensureExpanded( totalQuantityField, fieldsById, submittedValues );

		totalQuantityField = ready[ 0 ];
		fieldsById         = ready[ 1 ];
		submittedValues    = ready[ 2 ];

		function addIfQuantity( sourceId, countGroups ) {
			var sourceField = fieldsById[ sourceId ];

			// RP-013 — un gruppo come sorgente conta le sue righe (mai in `sum_all`).
			if ( countGroups && sourceField && 'repeater' === sourceField.type ) {
				if ( LFF.Conditions.isFieldVisible( sourceField, fieldsById, submittedValues ) ) {
					total += rowCount( submittedValues[ sourceId ] );
				}

				return;
			}

			if ( ! sourceField || 'quantity' !== sourceField.type ) {
				return;
			}

			if ( ! LFF.Conditions.isFieldVisible( sourceField, fieldsById, submittedValues ) ) {
				return;
			}

			total += toQuantity( submittedValues[ sourceId ] );
		}

		if ( totalQuantityField.sum_all ) {
			Object.keys( fieldsById ).forEach( function ( sourceId ) {
				addIfQuantity( sourceId, false );
			} );
			return total;
		}

		var sourceFields = Array.isArray( totalQuantityField.source_fields ) ? totalQuantityField.source_fields : [];

		sourceFields.forEach( function ( source ) {
			if ( ! source || 'object' !== typeof source ) {
				return;
			}

			addIfQuantity( String( source.field_id || '' ), true );
		} );

		return total;
	}

	/**
	 * Stesso raggruppamento a migliaia di `number_format()`/`number_format_i18n()`
	 * lato PHP, con lo stesso separatore decimale/migliaia della locale
	 * corrente (passato da `Frontend\Assets::localized_data()` — gli stessi
	 * valori letti da `$wp_locale->number_format`, la fonte usata
	 * internamente da `number_format_i18n()`).
	 *
	 * @param {number} number   Valore da formattare.
	 * @param {number} decimals Numero di decimali.
	 * @return {string}
	 */
	function formatNumber( number, decimals ) {
		// M-06 — stesso arrotondamento del PHP (`toFixed()` da solo darebbe 1.00 per 1.005).
		var rounded = LFF.Numbers.roundHalfUp( number, decimals );
		var fixed = Math.abs( rounded ).toFixed( decimals );
		var parts = fixed.split( '.' );
		var withThousands = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thousandsSep );
		var sign = rounded < 0 ? '-' : '';

		return sign + withThousands + ( parts[ 1 ] ? decimalPoint + parts[ 1 ] : '' );
	}

	/**
	 * Mirror di `TotalField::format_total()`.
	 *
	 * @param {number} total      Totale calcolato.
	 * @param {Object} totalField Configurazione del campo Totale.
	 * @return {string}
	 */
	function format( total, totalField ) {
		var decimals = parseInt( totalField.decimals, 10 );
		decimals = isNaN( decimals ) ? 0 : Math.max( 0, Math.min( 10, decimals ) );

		var number = formatNumber( total, decimals );

		if ( 'currency' !== totalField.display_mode ) {
			return number;
		}

		var symbol = totalField.currency_symbol || '';

		return 'after' === totalField.currency_position ? number + symbol : symbol + number;
	}

	LFF.Calculations = {
		compute: compute,
		computeQuantity: computeQuantity,
		computeRowSubtotal: computeRowSubtotal,
		format: format,
		resolveTieredOption: resolveTieredOption,
		resolveQuantityValue: resolveQuantityValue,
		resolveOwnPrice: resolveOwnPrice
	};
} )( window.LogicooFormFrontend, window.LogicooFormFrontendData );
