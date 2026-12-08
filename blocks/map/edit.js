/**
 * Route map block: settings in the sidebar, live preview in the editor.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useState = wp.element.useState;
	var __ = wp.i18n.__;
	var C = wp.components;
	var be = wp.blockEditor;
	var useSelect = wp.data.useSelect;

	var MODES = [
		{ value: 'current', label: __( 'Current trip (latest step)', 'trippost' ) },
		{ value: 'trip', label: __( 'One trip', 'trippost' ) },
		{ value: 'all', label: __( 'All trips', 'trippost' ) },
		{ value: 'post', label: __( 'This post (mini map)', 'trippost' ) },
	];

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var mapEl = useRef();
		var _s = useState( 'loading' );
		var state = _s[ 0 ];
		var setState = _s[ 1 ];

		var ctx = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				postId: editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0,
				trips: select( 'core' ).getEntityRecords( 'taxonomy', 'trippost_trip', { per_page: 100, orderby: 'name', order: 'desc' } ),
			};
		}, [] );

		useEffect(
			function () {
				var cancelled = false;
				setState( 'loading' );
				wp.apiFetch( {
					path: '/trippost/v1/map-data?mode=' + a.mode + '&trip=' + ( a.tripId || 0 ) + '&post=' + ( ctx.postId || 0 ),
				} )
					.then( function ( data ) {
						if ( cancelled || ! mapEl.current ) {
							return;
						}
						setState( data.steps && data.steps.length ? 'ok' : 'empty' );
						window.TripPost.render( mapEl.current, data );
					} )
					.catch( function () {
						if ( ! cancelled ) {
							setState( 'error' );
						}
					} );
				return function () {
					cancelled = true;
				};
			},
			[ a.mode, a.tripId, ctx.postId ]
		);

		var tripOptions = [ { value: 0, label: __( '— Choose a trip —', 'trippost' ) } ].concat(
			( ctx.trips || [] ).map( function ( t ) {
				return { value: t.id, label: t.name };
			} )
		);

		var notes = {
			empty:
				a.mode === 'post'
					? __( 'This post has no saved location yet. Set one in the Location panel and save; on the site the map stays hidden until then.', 'trippost' )
					: __( 'No steps with a location yet. On the site the map stays hidden until there are.', 'trippost' ),
			error: __( 'Could not load the map preview.', 'trippost' ),
		};

		return el(
			'div',
			be.useBlockProps( { className: 'trippost-map-wrap' } ),
			el(
				be.InspectorControls,
				null,
				el(
					C.PanelBody,
					{ title: __( 'Map', 'trippost' ) },
					el( C.SelectControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Show', 'trippost' ),
						value: a.mode,
						options: MODES,
						onChange: function ( v ) {
							set( { mode: v } );
						},
					} ),
					a.mode === 'trip'
						? el( C.SelectControl, {
								__nextHasNoMarginBottom: true,
								label: __( 'Trip', 'trippost' ),
								value: a.tripId,
								options: tripOptions,
								onChange: function ( v ) {
									set( { tripId: parseInt( v, 10 ) || 0 } );
								},
						  } )
						: null,
					el( C.RangeControl, {
						__nextHasNoMarginBottom: true,
						label: __( 'Height (px)', 'trippost' ),
						value: a.height,
						min: 150,
						max: 900,
						step: 10,
						onChange: function ( v ) {
							set( { height: v || 450 } );
						},
					} )
				)
			),
			state === 'empty' || state === 'error' ? el( C.Notice, { status: state === 'error' ? 'error' : 'info', isDismissible: false }, notes[ state ] ) : null,
			el( 'div', {
				ref: mapEl,
				className: 'trippost-map',
				style: { height: a.height + 'px', display: state === 'ok' || state === 'loading' ? 'block' : 'none' },
			} )
		);
	}

	wp.blocks.registerBlockType( 'trippost/map', {
		edit: Edit,
		save: function () {
			return null; // Rendered by PHP.
		},
	} );
} )( window.wp );
