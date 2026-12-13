export function formatTimeLeft( seconds: number ) {
	const minutes = Math.floor( seconds / 60 );
	return `${ minutes }:${ String( seconds % 60 ).padStart( 2, "0" ) }`;
}

const TIME_UNITS: Array< [ Intl.RelativeTimeFormatUnit, number ] > = [
	[ "day", 86400 ],
	[ "hour", 3600 ],
	[ "minute", 60 ],
];

// WordPress locales such as pt_PT_ao90 are not all valid BCP 47 tags; an
// invalid one is worded in English instead of breaking the screen.
export function inLocale< T >( locale: string, make: ( tag: string ) => T ): T {
	try {
		return make( locale );
	} catch ( error ) {
		if ( error instanceof RangeError ) {
			return make( "en" );
		}
		throw error;
	}
}

// An unreadable timestamp must not be worded as "now".
export function isReadableTime( iso: string ) {
	return iso !== "" && ! Number.isNaN( Date.parse( iso ) );
}

// "3 minutes ago" in the language the copy is in, so a site set to another
// language never mixes its date format into an English sentence.
export function timeAgo( iso: string, locale: string ) {
	// Clamped to now: a website clock ahead of MoraWP must not read "in 2 minutes".
	const seconds = Math.min(
		0,
		Math.round( ( Date.parse( iso ) - Date.now() ) / 1000 ),
	);
	const format = inLocale(
		locale,
		( tag ) => new Intl.RelativeTimeFormat( tag, { numeric: "auto" } ),
	);
	for ( const [ unit, size ] of TIME_UNITS ) {
		if ( Math.abs( seconds ) >= size ) {
			return format.format( Math.round( seconds / size ), unit );
		}
	}
	return format.format( 0, "second" );
}
