/* global bolAdminData, DOMParser */
( function () {
	'use strict';

	const { __, sprintf } = wp.i18n;

	// Upgrade the custom tracking JS textareas to CodeMirror editors, when available.
	// wp.codeEditor.initialize() keeps the underlying <textarea> in sync on change, so
	// regular form submission continues to work with no other changes needed.
	const codeEditorSettings =
		( typeof bolAdminData !== 'undefined' &&
			bolAdminData.codeEditorSettings ) ||
		false;

	if ( codeEditorSettings && wp.codeEditor ) {
		[ 'bol_redirect_js', 'bol_keep_js' ].forEach( function ( id ) {
			const el = document.getElementById( id );
			if ( ! el ) {
				return;
			}

			const settings = Object.assign( {}, codeEditorSettings, {
				codemirror: Object.assign( {}, codeEditorSettings.codemirror, {
					placeholder: el.getAttribute( 'placeholder' ) || '',
					readOnly: el.disabled ? 'nocursor' : false,
					viewportMargin: Infinity,
				} ),
			} );

			const editor = wp.codeEditor.initialize( id, settings );
			if ( id === 'bol_redirect_js' && editor && editor.codemirror ) {
				editor.codemirror.on( 'change', function () {
					toggleRedirectDelay();
				} );
			}
		} );
	}

	// Grey out the JS-hybrid-only tracking JS row when Server-side (PHP) routing is selected --
	// the fields still submit normally either way, this is purely a visual cue.
	const methodRadios = document.querySelectorAll(
		'input[name="bol_method"]'
	);
	const customJsRow = document.getElementById( 'bol-custom-js-row' );
	let hasCspViolation = false;

	const toggleCustomJsRow = function () {
		const selected = document.querySelector(
			'input[name="bol_method"]:checked'
		);
		if ( customJsRow ) {
			customJsRow.classList.toggle(
				'bol-row-inactive',
				! selected || 'js_hybrid' !== selected.value
			);
		}
		const warningEl = document.getElementById( 'bol-csp-warning' );
		if ( warningEl ) {
			const isHybrid = selected && 'js_hybrid' === selected.value;
			warningEl.style.display =
				isHybrid && hasCspViolation ? 'block' : 'none';
		}
	};

	function toggleRedirectDelay() {
		const delayInput = document.getElementById( 'bol_redirect_delay' );
		if ( ! delayInput ) {
			return;
		}

		const redirectJsEl = document.getElementById( 'bol_redirect_js' );
		const methodSelected = document.querySelector(
			'input[name="bol_method"]:checked'
		);
		const isHybrid = methodSelected && 'js_hybrid' === methodSelected.value;

		let hasCode = false;
		if ( redirectJsEl ) {
			const editorEl = redirectJsEl.nextSibling;
			if (
				editorEl &&
				editorEl.classList &&
				editorEl.classList.contains( 'CodeMirror' ) &&
				editorEl.CodeMirror
			) {
				hasCode = !! editorEl.CodeMirror.getValue().trim();
			} else {
				hasCode = !! redirectJsEl.value.trim();
			}
		}

		const canEditJs =
			typeof bolAdminData !== 'undefined' && bolAdminData.canEditJs;

		if ( canEditJs ) {
			delayInput.disabled = ! ( isHybrid && hasCode );
		}
	}

	methodRadios.forEach( function ( radio ) {
		radio.addEventListener( 'change', function () {
			toggleCustomJsRow();
			toggleRedirectDelay();
		} );
	} );

	// Asynchronously fetch the site's homepage to inspect its Content-Security-Policy (CSP).
	// Alerts the admin if a CSP blocks 'unsafe-eval' (which is required by the Client-side JS Hybrid routing's client-side tracking hooks).
	const checkHomepageCsp = function () {
		const warningEl = document.getElementById( 'bol-csp-warning' );
		if (
			! warningEl ||
			typeof bolAdminData === 'undefined' ||
			! bolAdminData.homeUrl
		) {
			return;
		}

		const isUnsafeEvalAllowed = function ( cspString ) {
			const policies = cspString.split( ',' );
			for ( let i = 0; i < policies.length; i++ ) {
				const policy = policies[ i ];
				const directives = policy.split( ';' );
				let scriptSrcFound = false;
				let defaultSrcFound = false;
				let scriptSrcAllowsEval = false;
				let defaultSrcAllowsEval = false;

				for ( let j = 0; j < directives.length; j++ ) {
					const dir = directives[ j ].trim();
					const parts = dir.split( /\s+/ );
					const name = parts[ 0 ].toLowerCase();
					const values = parts.slice( 1 );

					if ( name === 'script-src' ) {
						scriptSrcFound = true;
						const lowerValues = values.map( function ( v ) {
							return v.toLowerCase();
						} );
						if ( lowerValues.indexOf( "'unsafe-eval'" ) !== -1 ) {
							scriptSrcAllowsEval = true;
						}
					} else if ( name === 'default-src' ) {
						defaultSrcFound = true;
						const lowerValues = values.map( function ( v ) {
							return v.toLowerCase();
						} );
						if ( lowerValues.indexOf( "'unsafe-eval'" ) !== -1 ) {
							defaultSrcAllowsEval = true;
						}
					}
				}

				if ( scriptSrcFound && ! scriptSrcAllowsEval ) {
					return false;
				}
				if (
					! scriptSrcFound &&
					defaultSrcFound &&
					! defaultSrcAllowsEval
				) {
					return false;
				}
			}
			return true;
		};

		const showCspWarning = function () {
			hasCspViolation = true;
			const p = warningEl.querySelector( 'p' );
			if ( p ) {
				p.textContent = __(
					"Warning: A Content Security Policy (CSP) was detected on your homepage that appears to block 'unsafe-eval'. Since custom tracking snippets are executed using client-side eval, they may not run on your frontend homepage. Please add 'unsafe-eval' to your CSP's script-src directive to allow these snippets to execute.",
					'bol-split-testing'
				);
			}
			toggleCustomJsRow();
		};

		fetch( bolAdminData.homeUrl )
			.then( function ( response ) {
				const cspHeader = response.headers.get(
					'content-security-policy'
				);
				if ( cspHeader ) {
					if ( ! isUnsafeEvalAllowed( cspHeader ) ) {
						showCspWarning();
						return;
					}
				}
				return response.text();
			} )
			.then( function ( htmlText ) {
				if ( ! htmlText ) {
					return;
				}
				try {
					const parser = new DOMParser();
					const doc = parser.parseFromString( htmlText, 'text/html' );
					const metaCsp = doc.querySelector(
						'meta[http-equiv="content-security-policy" i]'
					);
					if ( metaCsp ) {
						const cspContent = metaCsp.getAttribute( 'content' );
						if (
							cspContent &&
							! isUnsafeEvalAllowed( cspContent )
						) {
							showCspWarning();
						}
					}
				} catch ( e ) {
					const match = htmlText.match(
						/<meta[^>]+http-equiv=["']content-security-policy["'][^>]+content=["']([^"']+)["']/i
					);
					if (
						match &&
						match[ 1 ] &&
						! isUnsafeEvalAllowed( match[ 1 ] )
					) {
						showCspWarning();
					}
				}
			} )
			.catch( function () {
				// Suppress network/parsing errors so the settings UI doesn't break
			} );
	};

	const range = document.getElementById( 'bol_percentage_range' );
	const number = document.getElementById( 'bol-percentage-number' );

	if ( range && number ) {
		range.addEventListener( 'input', function () {
			number.value = range.value;
		} );

		number.addEventListener( 'input', function () {
			const val = Math.min(
				100,
				Math.max( 0, parseInt( number.value, 10 ) || 0 )
			);
			range.value = val;
		} );
	}

	const siteTz =
		( typeof bolAdminData !== 'undefined' && bolAdminData.siteTz ) || '';
	const dayLabels =
		( typeof bolAdminData !== 'undefined' && bolAdminData.dayLabels ) || {};
	const dayKeys = [ 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];

	const statusRadios = document.querySelectorAll(
		'#bol-status-fieldset input[name="bol_status"]'
	);
	const scheduleRow = document.getElementById( 'bol-schedule-row' );
	const tzNotice = document.getElementById( 'bol-tz-mismatch-notice' );
	const timeTzTranslation = document.getElementById(
		'bol-time-tz-translation'
	);
	const dayCheckboxes = document.querySelectorAll( '.bol-schedule-day' );
	const timeStartEl = document.getElementById( 'bol_schedule_time_start' );
	const timeEndEl = document.getElementById( 'bol_schedule_time_end' );
	const calendar = document.getElementById( 'bol-calendar' );

	const toggleScheduleRow = function () {
		const selected = document.querySelector(
			'#bol-status-fieldset input[name="bol_status"]:checked'
		);
		if ( scheduleRow ) {
			scheduleRow.style.display =
				selected && selected.value === 'conditional' ? '' : 'none';
		}
	};

	statusRadios.forEach( function ( radio ) {
		radio.addEventListener( 'change', toggleScheduleRow );
	} );

	// Flag when the admin's own browser timezone differs from the site's configured timezone.
	let browserTz = '';
	let tzMismatch = false;
	try {
		browserTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
		tzMismatch = !! ( siteTz && browserTz && browserTz !== siteTz );
	} catch ( e ) {
		// Intl unsupported -- skip the mismatch check.
	}

	if ( tzNotice && tzMismatch ) {
		tzNotice.textContent = sprintf(
			/* translators: %1$s: admin's browser timezone, %2$s: site's configured timezone */
			__(
				"Your browser is in %1$s; schedule times above are evaluated in the site's timezone, %2$s.",
				'bol-split-testing'
			),
			browserTz,
			siteTz
		);
		tzNotice.style.display = '';
	}

	// Converts a "HH:MM" wall-clock time in `tz` (evaluated against today's date) to the
	// equivalent instant, expressed as a Date. Uses the standard Intl round-trip trick:
	// format a guessed instant in `tz`, read the offset implied by the wall-clock result,
	// then correct the guess by that offset. Accurate outside of the instant a DST
	// transition itself occurs, which is fine for an informational helper string.
	const siteTimeToInstant = function ( timeStr, tz ) {
		const parts = timeStr.split( ':' );
		const hour = parseInt( parts[ 0 ], 10 ) || 0;
		const minute = parseInt( parts[ 1 ], 10 ) || 0;

		const now = new Date();
		const guess = Date.UTC(
			now.getUTCFullYear(),
			now.getUTCMonth(),
			now.getUTCDate(),
			hour,
			minute
		);

		const fmt = new Intl.DateTimeFormat( 'en-US', {
			timeZone: tz,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
		} );
		const map = {};
		fmt.formatToParts( new Date( guess ) ).forEach( function ( p ) {
			map[ p.type ] = p.value;
		} );
		const wallAsUtc = Date.UTC(
			parseInt( map.year, 10 ),
			parseInt( map.month, 10 ) - 1,
			parseInt( map.day, 10 ),
			parseInt( map.hour, 10 ),
			parseInt( map.minute, 10 )
		);
		const offset = wallAsUtc - guess;

		return new Date( guess - offset );
	};

	const formatBrowserTime = function ( instant ) {
		return instant.toLocaleTimeString( [], {
			hour: 'numeric',
			minute: '2-digit',
		} );
	};

	const updateTimeTranslation = function () {
		if (
			! timeTzTranslation ||
			! tzMismatch ||
			! timeStartEl ||
			! timeEndEl
		) {
			return;
		}

		try {
			const startInstant = siteTimeToInstant( timeStartEl.value, siteTz );
			const endInstant = siteTimeToInstant( timeEndEl.value, siteTz );

			timeTzTranslation.textContent = sprintf(
				/* translators: %1$s: start time, %2$s: end time, both in the admin's browser timezone; %3$s: browser timezone name */
				__(
					"That's %1$s–%2$s in your browser's timezone (%3$s).",
					'bol-split-testing'
				),
				formatBrowserTime( startInstant ),
				formatBrowserTime( endInstant ),
				browserTz
			);
			timeTzTranslation.style.display = '';
		} catch ( e ) {
			// Intl unsupported -- leave the translation hidden.
		}
	};

	const minutesOf = function ( timeStr ) {
		const parts = timeStr.split( ':' );
		return (
			( parseInt( parts[ 0 ], 10 ) || 0 ) * 60 +
			( parseInt( parts[ 1 ], 10 ) || 0 )
		);
	};

	const renderCalendar = function () {
		if ( ! calendar ) {
			return;
		}

		const activeDays = [];
		dayCheckboxes.forEach( function ( cb ) {
			if ( cb.checked ) {
				activeDays.push( cb.value );
			}
		} );

		const start = minutesOf( timeStartEl.value || '00:00' );
		const end = minutesOf( timeEndEl.value || '23:59' );
		const overnight = end <= start;

		calendar.innerHTML = '';

		dayKeys.forEach( function ( day, idx ) {
			const col = document.createElement( 'div' );
			col.className = 'bol-cal-day';

			const label = document.createElement( 'div' );
			label.className = 'bol-cal-day-label';
			label.textContent =
				dayLabels[ day ] ||
				day.charAt( 0 ).toUpperCase() + day.slice( 1 );
			col.appendChild( label );

			const track = document.createElement( 'div' );
			track.className = 'bol-cal-track';

			const addSpan = function ( fromMin, toMin ) {
				const span = document.createElement( 'div' );
				span.className = 'bol-cal-active';
				span.style.top = ( fromMin / 1440 ) * 100 + '%';
				span.style.height = ( ( toMin - fromMin ) / 1440 ) * 100 + '%';
				track.appendChild( span );
			};

			const todayActive = activeDays.indexOf( day ) !== -1;
			const yesterday = dayKeys[ ( idx + 6 ) % 7 ];
			const yesterdayActive = activeDays.indexOf( yesterday ) !== -1;

			if ( ! overnight ) {
				if ( todayActive ) {
					addSpan( start, end );
				}
			} else {
				if ( todayActive ) {
					addSpan( start, 1440 );
				}
				if ( yesterdayActive ) {
					addSpan( 0, end );
				}
			}

			col.appendChild( track );
			calendar.appendChild( col );
		} );
	};

	dayCheckboxes.forEach( function ( cb ) {
		cb.addEventListener( 'change', renderCalendar );
	} );
	if ( timeStartEl ) {
		timeStartEl.addEventListener( 'input', renderCalendar );
		timeStartEl.addEventListener( 'input', updateTimeTranslation );
	}
	if ( timeEndEl ) {
		timeEndEl.addEventListener( 'input', renderCalendar );
		timeEndEl.addEventListener( 'input', updateTimeTranslation );
	}

	const redirectJsEl = document.getElementById( 'bol_redirect_js' );
	if ( redirectJsEl ) {
		redirectJsEl.addEventListener( 'input', toggleRedirectDelay );
	}

	toggleScheduleRow();
	toggleCustomJsRow();
	toggleRedirectDelay();
	renderCalendar();
	updateTimeTranslation();
	checkHomepageCsp();
} )();
