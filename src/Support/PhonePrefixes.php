<?php
/**
 * Elenco dei prefissi telefonici internazionali per il campo "Numero di
 * telefono" (LF-014).
 *
 * @package LogicooForm
 */

namespace LogicooForm\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fonte unica di verità lato server per il menu a tendina del prefisso
 * internazionale (`Fields\TelField::render()`) e per la validazione
 * server-side (`Validation\Rules\PhoneNumberRule`, che verifica il prefisso
 * inviato contro questo stesso elenco — mai fidarsi del solo controllo
 * client), oltre che per il selettore "Prefisso prestabilito" del pannello
 * proprietà del builder admin (`Admin\Assets::phone_prefix_options()`,
 * passato al JS con i nomi dei paesi già tradotti: nessuna copia lato JS).
 *
 * `iso` (codice ISO 3166-1 alpha-2) è usato dal frontend
 * (`Fields\TelField`) per mostrare "XX (+dial)" nel menu a tendina invece
 * della bandiera in emoji, che Windows non sa disegnare (mostra le due
 * lettere in chiaro davanti al nome). Distingue anche i pochi prefissi
 * condivisi da più paesi (`+1`: Stati Uniti/Canada/Repubblica Dominicana).
 *
 * **Copertura deliberatamente non esaustiva**: tutta l'Europa, le
 * Americhe principali, i mercati principali di Asia/Medio Oriente/
 * Africa/Oceania — non tutti gli indicativi ISO/ITU. Per estenderla basta
 * aggiungere righe qui: è l'unico elenco.
 */
final class PhonePrefixes {

	/**
	 * @return array<int, array{dial: string, name: string, flag: string, iso: string}>
	 */
	public static function all(): array {
		return array(
			array(
				'dial' => '+39',
				'name' => __( 'Italy', 'logicoo-form' ),
				'flag' => '🇮🇹',
				'iso'  => 'IT',
			),
			array(
				'dial' => '+33',
				'name' => __( 'France', 'logicoo-form' ),
				'flag' => '🇫🇷',
				'iso'  => 'FR',
			),
			array(
				'dial' => '+49',
				'name' => __( 'Germany', 'logicoo-form' ),
				'flag' => '🇩🇪',
				'iso'  => 'DE',
			),
			array(
				'dial' => '+34',
				'name' => __( 'Spain', 'logicoo-form' ),
				'flag' => '🇪🇸',
				'iso'  => 'ES',
			),
			array(
				'dial' => '+351',
				'name' => __( 'Portugal', 'logicoo-form' ),
				'flag' => '🇵🇹',
				'iso'  => 'PT',
			),
			array(
				'dial' => '+44',
				'name' => __( 'United Kingdom', 'logicoo-form' ),
				'flag' => '🇬🇧',
				'iso'  => 'GB',
			),
			array(
				'dial' => '+353',
				'name' => __( 'Ireland', 'logicoo-form' ),
				'flag' => '🇮🇪',
				'iso'  => 'IE',
			),
			array(
				'dial' => '+31',
				'name' => __( 'Netherlands', 'logicoo-form' ),
				'flag' => '🇳🇱',
				'iso'  => 'NL',
			),
			array(
				'dial' => '+32',
				'name' => __( 'Belgium', 'logicoo-form' ),
				'flag' => '🇧🇪',
				'iso'  => 'BE',
			),
			array(
				'dial' => '+352',
				'name' => __( 'Luxembourg', 'logicoo-form' ),
				'flag' => '🇱🇺',
				'iso'  => 'LU',
			),
			array(
				'dial' => '+41',
				'name' => __( 'Switzerland', 'logicoo-form' ),
				'flag' => '🇨🇭',
				'iso'  => 'CH',
			),
			array(
				'dial' => '+43',
				'name' => __( 'Austria', 'logicoo-form' ),
				'flag' => '🇦🇹',
				'iso'  => 'AT',
			),
			array(
				'dial' => '+45',
				'name' => __( 'Denmark', 'logicoo-form' ),
				'flag' => '🇩🇰',
				'iso'  => 'DK',
			),
			array(
				'dial' => '+46',
				'name' => __( 'Sweden', 'logicoo-form' ),
				'flag' => '🇸🇪',
				'iso'  => 'SE',
			),
			array(
				'dial' => '+47',
				'name' => __( 'Norway', 'logicoo-form' ),
				'flag' => '🇳🇴',
				'iso'  => 'NO',
			),
			array(
				'dial' => '+358',
				'name' => __( 'Finland', 'logicoo-form' ),
				'flag' => '🇫🇮',
				'iso'  => 'FI',
			),
			array(
				'dial' => '+354',
				'name' => __( 'Iceland', 'logicoo-form' ),
				'flag' => '🇮🇸',
				'iso'  => 'IS',
			),
			array(
				'dial' => '+48',
				'name' => __( 'Poland', 'logicoo-form' ),
				'flag' => '🇵🇱',
				'iso'  => 'PL',
			),
			array(
				'dial' => '+420',
				'name' => __( 'Czech Republic', 'logicoo-form' ),
				'flag' => '🇨🇿',
				'iso'  => 'CZ',
			),
			array(
				'dial' => '+421',
				'name' => __( 'Slovakia', 'logicoo-form' ),
				'flag' => '🇸🇰',
				'iso'  => 'SK',
			),
			array(
				'dial' => '+36',
				'name' => __( 'Hungary', 'logicoo-form' ),
				'flag' => '🇭🇺',
				'iso'  => 'HU',
			),
			array(
				'dial' => '+40',
				'name' => __( 'Romania', 'logicoo-form' ),
				'flag' => '🇷🇴',
				'iso'  => 'RO',
			),
			array(
				'dial' => '+359',
				'name' => __( 'Bulgaria', 'logicoo-form' ),
				'flag' => '🇧🇬',
				'iso'  => 'BG',
			),
			array(
				'dial' => '+30',
				'name' => __( 'Greece', 'logicoo-form' ),
				'flag' => '🇬🇷',
				'iso'  => 'GR',
			),
			array(
				'dial' => '+385',
				'name' => __( 'Croatia', 'logicoo-form' ),
				'flag' => '🇭🇷',
				'iso'  => 'HR',
			),
			array(
				'dial' => '+386',
				'name' => __( 'Slovenia', 'logicoo-form' ),
				'flag' => '🇸🇮',
				'iso'  => 'SI',
			),
			array(
				'dial' => '+381',
				'name' => __( 'Serbia', 'logicoo-form' ),
				'flag' => '🇷🇸',
				'iso'  => 'RS',
			),
			array(
				'dial' => '+387',
				'name' => __( 'Bosnia and Herzegovina', 'logicoo-form' ),
				'flag' => '🇧🇦',
				'iso'  => 'BA',
			),
			array(
				'dial' => '+382',
				'name' => __( 'Montenegro', 'logicoo-form' ),
				'flag' => '🇲🇪',
				'iso'  => 'ME',
			),
			array(
				'dial' => '+389',
				'name' => __( 'North Macedonia', 'logicoo-form' ),
				'flag' => '🇲🇰',
				'iso'  => 'MK',
			),
			array(
				'dial' => '+355',
				'name' => __( 'Albania', 'logicoo-form' ),
				'flag' => '🇦🇱',
				'iso'  => 'AL',
			),
			array(
				'dial' => '+372',
				'name' => __( 'Estonia', 'logicoo-form' ),
				'flag' => '🇪🇪',
				'iso'  => 'EE',
			),
			array(
				'dial' => '+371',
				'name' => __( 'Latvia', 'logicoo-form' ),
				'flag' => '🇱🇻',
				'iso'  => 'LV',
			),
			array(
				'dial' => '+370',
				'name' => __( 'Lithuania', 'logicoo-form' ),
				'flag' => '🇱🇹',
				'iso'  => 'LT',
			),
			array(
				'dial' => '+356',
				'name' => __( 'Malta', 'logicoo-form' ),
				'flag' => '🇲🇹',
				'iso'  => 'MT',
			),
			array(
				'dial' => '+357',
				'name' => __( 'Cyprus', 'logicoo-form' ),
				'flag' => '🇨🇾',
				'iso'  => 'CY',
			),
			array(
				'dial' => '+380',
				'name' => __( 'Ukraine', 'logicoo-form' ),
				'flag' => '🇺🇦',
				'iso'  => 'UA',
			),
			array(
				'dial' => '+373',
				'name' => __( 'Moldova', 'logicoo-form' ),
				'flag' => '🇲🇩',
				'iso'  => 'MD',
			),
			array(
				'dial' => '+7',
				'name' => __( 'Russia', 'logicoo-form' ),
				'flag' => '🇷🇺',
				'iso'  => 'RU',
			),
			array(
				'dial' => '+90',
				'name' => __( 'Turkey', 'logicoo-form' ),
				'flag' => '🇹🇷',
				'iso'  => 'TR',
			),
			array(
				'dial' => '+377',
				'name' => __( 'Monaco', 'logicoo-form' ),
				'flag' => '🇲🇨',
				'iso'  => 'MC',
			),
			array(
				'dial' => '+378',
				'name' => __( 'San Marino', 'logicoo-form' ),
				'flag' => '🇸🇲',
				'iso'  => 'SM',
			),
			array(
				'dial' => '+379',
				'name' => __( 'Vatican City', 'logicoo-form' ),
				'flag' => '🇻🇦',
				'iso'  => 'VA',
			),
			array(
				'dial' => '+376',
				'name' => __( 'Andorra', 'logicoo-form' ),
				'flag' => '🇦🇩',
				'iso'  => 'AD',
			),
			array(
				'dial' => '+423',
				'name' => __( 'Liechtenstein', 'logicoo-form' ),
				'flag' => '🇱🇮',
				'iso'  => 'LI',
			),
			array(
				'dial' => '+1',
				'name' => __( 'United States', 'logicoo-form' ),
				'flag' => '🇺🇸',
				'iso'  => 'US',
			),
			array(
				'dial' => '+1',
				'name' => __( 'Canada', 'logicoo-form' ),
				'flag' => '🇨🇦',
				'iso'  => 'CA',
			),
			array(
				'dial' => '+52',
				'name' => __( 'Mexico', 'logicoo-form' ),
				'flag' => '🇲🇽',
				'iso'  => 'MX',
			),
			array(
				'dial' => '+55',
				'name' => __( 'Brazil', 'logicoo-form' ),
				'flag' => '🇧🇷',
				'iso'  => 'BR',
			),
			array(
				'dial' => '+54',
				'name' => __( 'Argentina', 'logicoo-form' ),
				'flag' => '🇦🇷',
				'iso'  => 'AR',
			),
			array(
				'dial' => '+56',
				'name' => __( 'Chile', 'logicoo-form' ),
				'flag' => '🇨🇱',
				'iso'  => 'CL',
			),
			array(
				'dial' => '+57',
				'name' => __( 'Colombia', 'logicoo-form' ),
				'flag' => '🇨🇴',
				'iso'  => 'CO',
			),
			array(
				'dial' => '+51',
				'name' => __( 'Peru', 'logicoo-form' ),
				'flag' => '🇵🇪',
				'iso'  => 'PE',
			),
			array(
				'dial' => '+58',
				'name' => __( 'Venezuela', 'logicoo-form' ),
				'flag' => '🇻🇪',
				'iso'  => 'VE',
			),
			array(
				'dial' => '+598',
				'name' => __( 'Uruguay', 'logicoo-form' ),
				'flag' => '🇺🇾',
				'iso'  => 'UY',
			),
			array(
				'dial' => '+593',
				'name' => __( 'Ecuador', 'logicoo-form' ),
				'flag' => '🇪🇨',
				'iso'  => 'EC',
			),
			array(
				'dial' => '+591',
				'name' => __( 'Bolivia', 'logicoo-form' ),
				'flag' => '🇧🇴',
				'iso'  => 'BO',
			),
			array(
				'dial' => '+595',
				'name' => __( 'Paraguay', 'logicoo-form' ),
				'flag' => '🇵🇾',
				'iso'  => 'PY',
			),
			array(
				'dial' => '+506',
				'name' => __( 'Costa Rica', 'logicoo-form' ),
				'flag' => '🇨🇷',
				'iso'  => 'CR',
			),
			array(
				'dial' => '+507',
				'name' => __( 'Panama', 'logicoo-form' ),
				'flag' => '🇵🇦',
				'iso'  => 'PA',
			),
			array(
				'dial' => '+1',
				'name' => __( 'Dominican Republic', 'logicoo-form' ),
				'flag' => '🇩🇴',
				'iso'  => 'DO',
			),
			array(
				'dial' => '+53',
				'name' => __( 'Cuba', 'logicoo-form' ),
				'flag' => '🇨🇺',
				'iso'  => 'CU',
			),
			array(
				'dial' => '+502',
				'name' => __( 'Guatemala', 'logicoo-form' ),
				'flag' => '🇬🇹',
				'iso'  => 'GT',
			),
			array(
				'dial' => '+86',
				'name' => __( 'China', 'logicoo-form' ),
				'flag' => '🇨🇳',
				'iso'  => 'CN',
			),
			array(
				'dial' => '+81',
				'name' => __( 'Japan', 'logicoo-form' ),
				'flag' => '🇯🇵',
				'iso'  => 'JP',
			),
			array(
				'dial' => '+82',
				'name' => __( 'South Korea', 'logicoo-form' ),
				'flag' => '🇰🇷',
				'iso'  => 'KR',
			),
			array(
				'dial' => '+91',
				'name' => __( 'India', 'logicoo-form' ),
				'flag' => '🇮🇳',
				'iso'  => 'IN',
			),
			array(
				'dial' => '+62',
				'name' => __( 'Indonesia', 'logicoo-form' ),
				'flag' => '🇮🇩',
				'iso'  => 'ID',
			),
			array(
				'dial' => '+66',
				'name' => __( 'Thailand', 'logicoo-form' ),
				'flag' => '🇹🇭',
				'iso'  => 'TH',
			),
			array(
				'dial' => '+84',
				'name' => __( 'Vietnam', 'logicoo-form' ),
				'flag' => '🇻🇳',
				'iso'  => 'VN',
			),
			array(
				'dial' => '+63',
				'name' => __( 'Philippines', 'logicoo-form' ),
				'flag' => '🇵🇭',
				'iso'  => 'PH',
			),
			array(
				'dial' => '+60',
				'name' => __( 'Malaysia', 'logicoo-form' ),
				'flag' => '🇲🇾',
				'iso'  => 'MY',
			),
			array(
				'dial' => '+65',
				'name' => __( 'Singapore', 'logicoo-form' ),
				'flag' => '🇸🇬',
				'iso'  => 'SG',
			),
			array(
				'dial' => '+92',
				'name' => __( 'Pakistan', 'logicoo-form' ),
				'flag' => '🇵🇰',
				'iso'  => 'PK',
			),
			array(
				'dial' => '+880',
				'name' => __( 'Bangladesh', 'logicoo-form' ),
				'flag' => '🇧🇩',
				'iso'  => 'BD',
			),
			array(
				'dial' => '+971',
				'name' => __( 'United Arab Emirates', 'logicoo-form' ),
				'flag' => '🇦🇪',
				'iso'  => 'AE',
			),
			array(
				'dial' => '+966',
				'name' => __( 'Saudi Arabia', 'logicoo-form' ),
				'flag' => '🇸🇦',
				'iso'  => 'SA',
			),
			array(
				'dial' => '+972',
				'name' => __( 'Israel', 'logicoo-form' ),
				'flag' => '🇮🇱',
				'iso'  => 'IL',
			),
			array(
				'dial' => '+974',
				'name' => __( 'Qatar', 'logicoo-form' ),
				'flag' => '🇶🇦',
				'iso'  => 'QA',
			),
			array(
				'dial' => '+965',
				'name' => __( 'Kuwait', 'logicoo-form' ),
				'flag' => '🇰🇼',
				'iso'  => 'KW',
			),
			array(
				'dial' => '+962',
				'name' => __( 'Jordan', 'logicoo-form' ),
				'flag' => '🇯🇴',
				'iso'  => 'JO',
			),
			array(
				'dial' => '+961',
				'name' => __( 'Lebanon', 'logicoo-form' ),
				'flag' => '🇱🇧',
				'iso'  => 'LB',
			),
			array(
				'dial' => '+20',
				'name' => __( 'Egypt', 'logicoo-form' ),
				'flag' => '🇪🇬',
				'iso'  => 'EG',
			),
			array(
				'dial' => '+212',
				'name' => __( 'Morocco', 'logicoo-form' ),
				'flag' => '🇲🇦',
				'iso'  => 'MA',
			),
			array(
				'dial' => '+216',
				'name' => __( 'Tunisia', 'logicoo-form' ),
				'flag' => '🇹🇳',
				'iso'  => 'TN',
			),
			array(
				'dial' => '+213',
				'name' => __( 'Algeria', 'logicoo-form' ),
				'flag' => '🇩🇿',
				'iso'  => 'DZ',
			),
			array(
				'dial' => '+27',
				'name' => __( 'South Africa', 'logicoo-form' ),
				'flag' => '🇿🇦',
				'iso'  => 'ZA',
			),
			array(
				'dial' => '+234',
				'name' => __( 'Nigeria', 'logicoo-form' ),
				'flag' => '🇳🇬',
				'iso'  => 'NG',
			),
			array(
				'dial' => '+254',
				'name' => __( 'Kenya', 'logicoo-form' ),
				'flag' => '🇰🇪',
				'iso'  => 'KE',
			),
			array(
				'dial' => '+61',
				'name' => __( 'Australia', 'logicoo-form' ),
				'flag' => '🇦🇺',
				'iso'  => 'AU',
			),
			array(
				'dial' => '+64',
				'name' => __( 'New Zealand', 'logicoo-form' ),
				'flag' => '🇳🇿',
				'iso'  => 'NZ',
			),
		);
	}

	/**
	 * @param string $dial Prefisso da verificare (es. `+39`).
	 * @return bool
	 */
	public static function is_valid( string $dial ): bool {
		foreach ( self::all() as $entry ) {
			if ( $entry['dial'] === $dial ) {
				return true;
			}
		}

		return false;
	}
}
