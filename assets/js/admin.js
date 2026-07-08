/* global bolAdminData */
( function () {
	'use strict';

	const { __, sprintf } = wp.i18n;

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
	if ( tzNotice ) {
		try {
			const browserTz = Intl.DateTimeFormat().resolvedOptions().timeZone;
			if ( siteTz && browserTz && browserTz !== siteTz ) {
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
		} catch ( e ) {
			// Intl unsupported -- skip the mismatch check.
		}
	}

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
	}
	if ( timeEndEl ) {
		timeEndEl.addEventListener( 'input', renderCalendar );
	}

	toggleScheduleRow();
	renderCalendar();
} )();
