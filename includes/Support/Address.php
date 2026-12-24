<?php
/**
 * Address matching helpers.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

namespace ZestCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises destinations and matches them against zone and tax rules.
 *
 * Shoppers type their state freely ("Maharashtra", "maharashtra", "MH"). For
 * countries with a known list the state is mapped to its code, so a zone set
 * to "MH" matches however it was typed. Elsewhere states compare case-insensitively.
 */
final class Address {

	/**
	 * State lists: country => code => name.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function states(): array {
		$states = array(
			'IN' => array(
				'AN' => 'Andaman and Nicobar Islands',
				'AP' => 'Andhra Pradesh',
				'AR' => 'Arunachal Pradesh',
				'AS' => 'Assam',
				'BR' => 'Bihar',
				'CH' => 'Chandigarh',
				'CT' => 'Chhattisgarh',
				'DH' => 'Dadra and Nagar Haveli and Daman and Diu',
				'DL' => 'Delhi',
				'GA' => 'Goa',
				'GJ' => 'Gujarat',
				'HR' => 'Haryana',
				'HP' => 'Himachal Pradesh',
				'JK' => 'Jammu and Kashmir',
				'JH' => 'Jharkhand',
				'KA' => 'Karnataka',
				'KL' => 'Kerala',
				'LA' => 'Ladakh',
				'LD' => 'Lakshadweep',
				'MP' => 'Madhya Pradesh',
				'MH' => 'Maharashtra',
				'MN' => 'Manipur',
				'ML' => 'Meghalaya',
				'MZ' => 'Mizoram',
				'NL' => 'Nagaland',
				'OR' => 'Odisha',
				'PY' => 'Puducherry',
				'PB' => 'Punjab',
				'RJ' => 'Rajasthan',
				'SK' => 'Sikkim',
				'TN' => 'Tamil Nadu',
				'TG' => 'Telangana',
				'TR' => 'Tripura',
				'UP' => 'Uttar Pradesh',
				'UT' => 'Uttarakhand',
				'WB' => 'West Bengal',
			),
			'US' => array(
				'AL' => 'Alabama',
				'AK' => 'Alaska',
				'AZ' => 'Arizona',
				'AR' => 'Arkansas',
				'CA' => 'California',
				'CO' => 'Colorado',
				'CT' => 'Connecticut',
				'DE' => 'Delaware',
				'DC' => 'District of Columbia',
				'FL' => 'Florida',
				'GA' => 'Georgia',
				'HI' => 'Hawaii',
				'ID' => 'Idaho',
				'IL' => 'Illinois',
				'IN' => 'Indiana',
				'IA' => 'Iowa',
				'KS' => 'Kansas',
				'KY' => 'Kentucky',
				'LA' => 'Louisiana',
				'ME' => 'Maine',
				'MD' => 'Maryland',
				'MA' => 'Massachusetts',
				'MI' => 'Michigan',
				'MN' => 'Minnesota',
				'MS' => 'Mississippi',
				'MO' => 'Missouri',
				'MT' => 'Montana',
				'NE' => 'Nebraska',
				'NV' => 'Nevada',
				'NH' => 'New Hampshire',
				'NJ' => 'New Jersey',
				'NM' => 'New Mexico',
				'NY' => 'New York',
				'NC' => 'North Carolina',
				'ND' => 'North Dakota',
				'OH' => 'Ohio',
				'OK' => 'Oklahoma',
				'OR' => 'Oregon',
				'PA' => 'Pennsylvania',
				'RI' => 'Rhode Island',
				'SC' => 'South Carolina',
				'SD' => 'South Dakota',
				'TN' => 'Tennessee',
				'TX' => 'Texas',
				'UT' => 'Utah',
				'VT' => 'Vermont',
				'VA' => 'Virginia',
				'WA' => 'Washington',
				'WV' => 'West Virginia',
				'WI' => 'Wisconsin',
				'WY' => 'Wyoming',
			),
		);

		/**
		 * Filters known state lists (country => code => name).
		 *
		 * @param array $states States.
		 */
		return apply_filters( 'zestcart_states', $states );
	}

	/**
	 * Older or alternative names shoppers still type.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function aliases(): array {
		return array(
			'IN' => array(
				'orissa'                 => 'OR',
				'pondicherry'            => 'PY',
				'uttaranchal'            => 'UT',
				'new delhi'              => 'DL',
				'nct of delhi'           => 'DL',
				'tamilnadu'              => 'TN',
				'cg'                     => 'CT',
				'od'                     => 'OR',
				'ts'                     => 'TG',
				'uk'                     => 'UT',
				'daman and diu'          => 'DH',
				'dadra and nagar haveli' => 'DH',
			),
		);
	}

	/**
	 * Cleans a destination.
	 *
	 * @param array<string, mixed> $raw country, state, postcode, city.
	 * @return array{country: string, state: string, postcode: string, city: string}
	 */
	public static function destination( array $raw ): array {
		$country = strtoupper( trim( (string) ( $raw['country'] ?? '' ) ) );
		return array(
			'country'  => preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '',
			'state'    => self::state_code( $country, (string) ( $raw['state'] ?? '' ) ),
			'postcode' => self::postcode( (string) ( $raw['postcode'] ?? '' ) ),
			'city'     => trim( sanitize_text_field( (string) ( $raw['city'] ?? '' ) ) ),
		);
	}

	/**
	 * Maps a typed state to its code when the country has a list; otherwise trims it.
	 *
	 * @param string $country Country code.
	 * @param string $state   Typed state.
	 */
	public static function state_code( string $country, string $state ): string {
		$state = trim( sanitize_text_field( $state ) );
		$list  = self::states()[ $country ] ?? null;
		if ( '' === $state || ! $list ) {
			return $state;
		}
		$upper = strtoupper( $state );
		if ( isset( $list[ $upper ] ) ) {
			return $upper;
		}
		$lower = strtolower( $state );
		foreach ( $list as $code => $name ) {
			if ( strtolower( $name ) === $lower ) {
				return $code;
			}
		}
		return self::aliases()[ $country ][ $lower ] ?? $state;
	}

	/**
	 * Uppercase, no spaces.
	 *
	 * @param string $postcode Postcode.
	 */
	public static function postcode( string $postcode ): string {
		return strtoupper( (string) preg_replace( '/[\s-]+/', '', $postcode ) );
	}

	/**
	 * Whether a state rule matches. Empty rule = any state.
	 *
	 * @param string $rule    Rule (code or name).
	 * @param string $country Destination country.
	 * @param string $state   Destination state (normalised).
	 */
	public static function state_matches( string $rule, string $country, string $state ): bool {
		$rule = trim( $rule );
		if ( '' === $rule ) {
			return true;
		}
		return strcasecmp( self::state_code( $country, $rule ), $state ) === 0;
	}

	/**
	 * Whether a postcode matches one pattern: exact (411001), prefix (411*), or range (411000...411099).
	 *
	 * @param string $pattern  Pattern.
	 * @param string $postcode Destination postcode (normalised).
	 */
	public static function postcode_matches( string $pattern, string $postcode ): bool {
		$pattern = strtoupper( trim( $pattern ) );
		if ( '' === $pattern ) {
			return true;
		}
		if ( '' === $postcode ) {
			return false;
		}
		if ( str_contains( $pattern, '...' ) ) {
			list( $low, $high ) = array_map( array( self::class, 'postcode' ), explode( '...', $pattern, 2 ) );
			if ( ctype_digit( $low ) && ctype_digit( $high ) && ctype_digit( $postcode ) ) {
				return (int) $postcode >= (int) $low && (int) $postcode <= (int) $high;
			}
			return strcmp( $postcode, $low ) >= 0 && strcmp( $postcode, $high ) <= 0;
		}
		$pattern = self::postcode( $pattern );
		if ( str_ends_with( $pattern, '*' ) ) {
			return str_starts_with( $postcode, rtrim( $pattern, '*' ) );
		}
		return $pattern === $postcode;
	}
}
