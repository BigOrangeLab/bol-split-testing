/* global bolFrontendData, XMLHttpRequest */
( function () {
	'use strict';

	if ( typeof bolFrontendData === 'undefined' ) {
		return;
	}

	const data = bolFrontendData;

	const urlParams = new URLSearchParams( window.location.search );
	if ( urlParams.has( data.bypassParam ) ) {
		return;
	}

	const cookieName = 'bol_landing_variant';

	const pad = function ( n ) {
		return ( n < 10 ? '0' : '' ) + n;
	};

	// Reconstruct "now" as the site sees it (not the visitor's own timezone), since the
	// schedule was configured against the site's local time. Prefers the IANA timezone
	// name (DST-correct); falls back to a fixed UTC offset if only that was configured.
	const getSiteNowParts = function ( tz, offsetHours ) {
		if ( tz ) {
			try {
				const fmt = new Intl.DateTimeFormat( 'en-US', {
					timeZone: tz,
					hour12: false,
					year: 'numeric',
					month: '2-digit',
					day: '2-digit',
					hour: '2-digit',
					minute: '2-digit',
					weekday: 'short',
				} );
				const map = {};
				fmt.formatToParts( new Date() ).forEach( function ( p ) {
					map[ p.type ] = p.value;
				} );
				const hh = map.hour === '24' ? '00' : map.hour;
				return {
					stamp:
						map.year +
						'-' +
						map.month +
						'-' +
						map.day +
						'T' +
						hh +
						':' +
						map.minute,
					time: hh + ':' + map.minute,
					weekday: map.weekday.toLowerCase().slice( 0, 3 ),
				};
			} catch ( e ) {
				// Unsupported/invalid timeZone -- fall through to fixed-offset math below.
			}
		}

		const days = [ 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];
		const shifted = new Date( Date.now() + offsetHours * 3600000 );
		const y = shifted.getUTCFullYear();
		const mo = pad( shifted.getUTCMonth() + 1 );
		const d = pad( shifted.getUTCDate() );
		const h = pad( shifted.getUTCHours() );
		const mi = pad( shifted.getUTCMinutes() );

		return {
			stamp: y + '-' + mo + '-' + d + 'T' + h + ':' + mi,
			time: h + ':' + mi,
			weekday: days[ shifted.getUTCDay() ],
		};
	};

	const isScheduleActive = function ( sched ) {
		const now = getSiteNowParts( sched.timezone, sched.gmtOffset );

		if ( sched.start && now.stamp < sched.start ) {
			return false;
		}
		if ( sched.end && now.stamp > sched.end ) {
			return false;
		}

		const days = [ 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];
		const todayIdx = days.indexOf( now.weekday );
		const yesterday = days[ ( todayIdx + 6 ) % 7 ];

		if ( sched.timeEnd > sched.timeStart ) {
			return (
				sched.days.indexOf( now.weekday ) !== -1 &&
				now.time >= sched.timeStart &&
				now.time <= sched.timeEnd
			);
		}

		const inFirstLeg =
			sched.days.indexOf( now.weekday ) !== -1 &&
			now.time >= sched.timeStart;
		const inSecondLeg =
			sched.days.indexOf( yesterday ) !== -1 && now.time <= sched.timeEnd;
		return inFirstLeg || inSecondLeg;
	};

	if ( data.schedule && ! isScheduleActive( data.schedule ) ) {
		return;
	}

	const getCookie = function ( name ) {
		const value = '; ' + document.cookie;
		const parts = value.split( '; ' + name + '=' );
		if ( parts.length === 2 ) {
			return parts.pop().split( ';' ).shift();
		}
		return null;
	};

	const setCookie = function ( name, val, days ) {
		const date = new Date();
		date.setTime( date.getTime() + days * 24 * 60 * 60 * 1000 );
		const expires = '; expires=' + date.toUTCString();
		document.cookie =
			name + '=' + val + expires + '; path=/; SameSite=Lax; Secure';
	};

	// Runs an admin-configured custom JS snippet (e.g. a GA4 event) synchronously,
	// just before we navigate the browser away. Wrapped so a broken snippet can't block
	// the redirect/tracking it's meant to accompany.
	const runCustomJs = function ( code ) {
		if ( ! code ) {
			return;
		}
		// This script prints before GTM's own snippet, so GTM hasn't created
		// dataLayer yet. Guarantee it exists so a snippet's dataLayer.push()
		// works regardless of script order.
		window.dataLayer = window.dataLayer || [];
		try {
			// eslint-disable-next-line no-new-func
			new Function( code )();
		} catch ( e ) {
			// Swallow snippet errors -- redirect/tracking must still proceed.
		}
	};

	// Perform redirect either immediately or after a configurable delay to let custom tracking JS complete.
	const redirectWithDelay = function ( targetUrl, hasExecutedCustomJs ) {
		const delay = parseInt( data.redirectDelay, 10 );
		if ( hasExecutedCustomJs && data.redirectJs && delay > 0 ) {
			setTimeout( function () {
				window.location.replace( targetUrl );
			}, delay );
		} else {
			window.location.replace( targetUrl );
		}
	};

	const variant = getCookie( cookieName );

	if ( variant === 'redirect' ) {
		const hasCodeRun = !! ( data.redirectJs && data.redirectJsFireEvery );
		if ( data.redirectJsFireEvery ) {
			runCustomJs( data.redirectJs );
		}
		redirectWithDelay( data.targetUrl, hasCodeRun );
		return;
	} else if ( variant === 'keep' ) {
		return;
	}

	// Roll split decision
	const roll = Math.floor( Math.random() * 100 );

	if ( roll < data.percentage ) {
		setCookie( cookieName, 'redirect', 7 );
		runCustomJs( data.redirectJs );

		// Redirect to the uncached REST route which updates the DB redirects statistic and then redirects to the target app
		redirectWithDelay( data.redirectEndpoint, !! data.redirectJs );
	} else {
		setCookie( cookieName, 'keep', 7 );
		runCustomJs( data.keepJs );

		// Track background display asynchronously using fetch (with standard fallback)
		if ( window.fetch ) {
			fetch( data.trackUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { event: 'display' } ),
			} );
		} else {
			const xhr = new XMLHttpRequest();
			xhr.open( 'POST', data.trackUrl, true );
			xhr.setRequestHeader( 'Content-Type', 'application/json' );
			xhr.send( JSON.stringify( { event: 'display' } ) );
		}
	}
} )();
