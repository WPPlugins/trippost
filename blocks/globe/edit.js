/**
 * Route globe block: settings in the sidebar, a still placeholder in the
 * editor (the animation plays on the site).
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var C = wp.components;
	var be = wp.blockEditor;
	var useSelect = wp.data.useSelect;

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var trips = useSelect( function ( select ) {
			return select( 'core' ).getEntityRecords( 'taxonomy', 'trippost_trip', { per_page: 100, orderby: 'name', order: 'desc' } );
		}, [] );

		var tripOptions = [
			{ value: 0, label: __( 'Whole journey', 'trippost' ) },
			{ value: -1, label: __( 'Current trip (latest step)', 'trippost' ) },
		].concat(
			( trips || [] ).map( function ( t ) {
				return { value: t.id, label: t.name };
			} )
		);
		var tripLabel = '';
		tripOptions.forEach( function ( o ) {
			if ( o.value === a.trip ) {
				tripLabel = o.label;
			}
		} );
		if ( a.from || a.to ) {
			tripLabel = ( a.from || '…' ) + ' – ' + ( a.to || '…' );
		}
		var ratio = a.format.split( ':' );

		return el(
			'div',
			be.useBlockProps(),
			el(
				be.InspectorControls,
				null,
				el(
					C.PanelBody,
					{ title: __( 'Globe', 'trippost' ) },
					el( C.SelectControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Trip', 'trippost' ),
						value: a.trip,
						options: tripOptions,
						onChange: function ( v ) {
							set( { trip: parseInt( v, 10 ) || 0 } );
						},
					} ),
					el( C.TextControl, {
						__nextHasNoMarginBottom: true,
						type: 'date',
						label: __( 'Or from date', 'trippost' ),
						value: a.from,
						onChange: function ( v ) {
							set( { from: v || '' } );
						},
					} ),
					el( C.TextControl, {
						__nextHasNoMarginBottom: true,
						type: 'date',
						label: __( 'To date', 'trippost' ),
						help: __( 'Dates override the trip. Leave empty to use the trip.', 'trippost' ),
						value: a.to,
						onChange: function ( v ) {
							set( { to: v || '' } );
						},
					} ),
					el( C.SelectControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Camera', 'trippost' ),
						value: a.camera,
						options: [
							{ value: 'follow', label: __( 'Follow the route', 'trippost' ) },
							{ value: 'wide', label: __( 'Whole route', 'trippost' ) },
						],
						onChange: function ( v ) {
							set( { camera: v } );
						},
					} ),
					el( C.SelectControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Format', 'trippost' ),
						value: a.format,
						options: [
							{ value: '16:9', label: '16:9' },
							{ value: '9:16', label: __( '9:16 (Reels, Stories)', 'trippost' ) },
							{ value: '4:5', label: __( '4:5 (Instagram feed)', 'trippost' ) },
						],
						onChange: function ( v ) {
							set( { format: v } );
						},
					} ),
					el( C.SelectControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Speed', 'trippost' ),
						value: a.speed,
						options: [
							{ value: '0.5', label: __( 'Slow', 'trippost' ) },
							{ value: '1', label: __( 'Normal', 'trippost' ) },
							{ value: '2', label: __( 'Fast', 'trippost' ) },
						],
						onChange: function ( v ) {
							set( { speed: v } );
						},
					} ),
					el( C.ToggleControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Play when visible', 'trippost' ),
						checked: a.autoplay,
						onChange: function ( v ) {
							set( { autoplay: v } );
						},
					} ),
					el( C.ToggleControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Show controls for visitors', 'trippost' ),
						help: __( 'Lets visitors pick a trip, dates, speed and format.', 'trippost' ),
						checked: a.controls,
						onChange: function ( v ) {
							set( { controls: v } );
						},
					} )
				)
			),
			el(
				'div',
				{
					style: {
						aspectRatio: ratio[ 0 ] + ' / ' + ratio[ 1 ],
						maxHeight: '70vh',
						margin: '0 auto',
						background: 'radial-gradient(circle at 50% 47%, #1b3a59 0, #0b1a2a 28%, #080c12 29%)',
						borderRadius: '10px',
						color: '#e9eef3',
						display: 'flex',
						flexDirection: 'column',
						justifyContent: 'space-between',
						padding: '4% 5%',
						fontFamily: 'system-ui, sans-serif',
					},
				},
				el( 'div', { style: { fontWeight: 700, fontSize: '18px' } }, tripLabel ),
				el( 'div', { style: { color: '#f6c97e', fontSize: '13px' } }, __( 'Route globe · plays on the site', 'trippost' ) )
			)
		);
	}

	wp.blocks.registerBlockType( 'trippost/globe', {
		edit: Edit,
		save: function () {
			return null; // Rendered by PHP.
		},
	} );
} )( window.wp );
