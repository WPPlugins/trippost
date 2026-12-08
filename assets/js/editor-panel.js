/**
 * "Location" panel in the post sidebar: click or drag on the map, or type
 * coordinates. Saved as post meta together with the post.
 *
 * Searching a place and finding the place name of a map click use
 * OpenStreetMap Nominatim, from the author's browser. That only happens when
 * the administrator has switched on Place lookup (off by default); without
 * it, nothing in this panel contacts another site.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var C = wp.components;
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	var META = {
		lat: '_trippost_lat',
		lng: '_trippost_lng',
		place: '_trippost_place',
		country: '_trippost_country',
		skip: '_trippost_no_notify',
		visibility: '_trippost_visibility',
		odometer: '_trippost_odometer',
	};
	var NOMINATIM = 'https://nominatim.openstreetmap.org/';
	var LOOKUP = !! ( window.tripPostLookup || {} ).on; // Place lookup switched on.

	function toNum( v ) {
		if ( v === null || v === undefined || v === '' ) {
			return null;
		}
		var n = parseFloat( String( v ).replace( ',', '.' ) );
		return isNaN( n ) ? null : n;
	}

	/** Short place name from a Nominatim result: "Arusha, Tanzania". */
	function placeName( r ) {
		var a = r.address || {};
		var local = r.name || a.city || a.town || a.village || a.hamlet || a.suburb || a.county || a.state || '';
		var parts = [ local, a.country ].filter( Boolean );
		if ( parts.length === 2 && parts[ 0 ] === parts[ 1 ] ) {
			parts.pop();
		}
		return parts.join( ', ' ) || ( r.display_name || '' ).split( ',' ).slice( 0, 2 ).join( ',' );
	}

	function nominatim( path, params ) {
		if ( ! LOOKUP ) {
			return Promise.reject( new Error( 'Place lookup is off' ) );
		}
		var qs = Object.keys( params )
			.map( function ( k ) {
				return k + '=' + encodeURIComponent( params[ k ] );
			} )
			.join( '&' );
		return window
			.fetch( NOMINATIM + path + '?format=jsonv2&addressdetails=1&accept-language=en&' + qs )
			.then( function ( r ) {
				if ( ! r.ok ) {
					throw new Error( r.status );
				}
				return r.json();
			} );
	}

	/** Small Leaflet map: click or drag the pin to set the location. */
	function PickerMap( props ) {
		var ref = useRef();
		var mapRef = useRef();
		var markerRef = useRef();
		var onPick = useRef( props.onPick );
		onPick.current = props.onPick;

		useEffect( function () {
			var L = window.L;
			var TP = window.TripPost || {};
			var map = L.map( ref.current, { worldCopyJump: true } );
			// The site's default style: Simple (from the plugin) unless Online map tiles is on.
			var layer = TP.baseLayer && TP.baseLayer( TP.defaultKey() );
			if ( layer ) {
				layer.addTo( map );
			}
			map.on( 'click', function ( e ) {
				onPick.current( e.latlng.lat, e.latlng.lng );
			} );
			mapRef.current = map;
			setTimeout( function () {
				map.invalidateSize();
			}, 150 );
			return function () {
				map.remove();
				mapRef.current = null;
				markerRef.current = null;
			};
		}, [] );

		useEffect(
			function () {
				var L = window.L;
				var map = mapRef.current;
				if ( ! map ) {
					return;
				}
				if ( props.lat === null || props.lng === null ) {
					if ( markerRef.current ) {
						markerRef.current.remove();
						markerRef.current = null;
					}
					map.setView( [ 20, 0 ], 1 );
					return;
				}
				var ll = [ props.lat, props.lng ];
				if ( ! markerRef.current ) {
					markerRef.current = L.marker( ll, { draggable: true } ).addTo( map );
					markerRef.current.on( 'dragend', function ( e ) {
						var p = e.target.getLatLng();
						onPick.current( p.lat, p.lng );
					} );
					map.setView( ll, Math.max( map.getZoom() || 0, 8 ) );
				} else {
					markerRef.current.setLatLng( ll );
					if ( ! map.getBounds().contains( ll ) ) {
						map.panTo( ll );
					}
				}
			},
			[ props.lat, props.lng ]
		);

		return el( 'div', { ref: ref, className: 'trippost-panel-map' } );
	}

	// TP-location holds a place name, but Place lookup is off: say so, with a
	// button that switches it on and looks this post up (administrators).
	function lookupNotice() {
		var L = window.tripPostLookup || {};
		if ( ! L.waiting ) {
			return null;
		}
		return el(
			C.Notice,
			{ status: 'warning', isDismissible: false, className: 'trippost-lookup-notice' },
			el( 'p', { style: { margin: '0 0 6px' } }, __( 'TP-location holds a place name:', 'trippost' ) + ' ' + L.waiting + '. ' + __( 'It is not on the map yet, because Place lookup is off.', 'trippost' ) ),
			L.canTurn
				? el( C.Button, { variant: 'primary', href: L.turnOn }, __( 'Switch on Place lookup', 'trippost' ) )
				: el( 'p', { style: { margin: 0 } }, __( 'Ask an administrator to switch on Place lookup, or click the place on the map below.', 'trippost' ) ),
			L.canTurn ? el( 'p', { style: { margin: '6px 0 0' } }, el( 'a', { href: L.settings }, __( 'What does this do?', 'trippost' ) ) ) : null
		);
	}

	// Place lookup is off: no search, and a map click sets only the coordinates.
	// Says why, with a button for administrators. Not shown next to the
	// warning above, which already offers the same button.
	function offBox() {
		var L = window.tripPostLookup || {};
		if ( LOOKUP || L.waiting ) {
			return null;
		}
		return el(
			'div',
			{ className: 'trippost-lookup-off', style: { margin: '0 0 12px', padding: '8px 10px', background: '#f0f6fc', borderLeft: '4px solid #72aee6' } },
			el( 'p', { style: { margin: '0 0 6px' } }, __( 'Place search is off. Click on the map to place this post, and type the place name below.', 'trippost' ) ),
			el( 'p', { style: { margin: '0 0 6px' } }, __( 'With Place lookup on, you can search a place by name, and a click on the map fills in the place name. Your browser then sends the search text or the clicked coordinates to OpenStreetMap Nominatim.', 'trippost' ) ),
			L.canTurn
				? el(
						'p',
						{ style: { margin: 0 } },
						el( C.Button, { variant: 'secondary', href: L.turnOn }, __( 'Switch on Place lookup', 'trippost' ) ),
						' ',
						el( 'a', { href: L.settings }, __( 'What does this do?', 'trippost' ) )
				  )
				: el( 'p', { style: { margin: 0 } }, __( 'An administrator can switch it on under Trippost → Settings.', 'trippost' ) )
		);
	}

	function LocationPanel() {
		var post = useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return {
				meta: ed.getEditedPostAttribute( 'meta' ) || {},
				status: ed.getCurrentPostAttribute( 'status' ),
			};
		}, [] );
		var editPost = useDispatch( 'core/editor' ).editPost;

		var meta = post.meta;
		var lat = toNum( meta[ META.lat ] );
		var lng = toNum( meta[ META.lng ] );
		var has = lat !== null && lng !== null;

		var _q = useState( '' );
		var query = _q[ 0 ];
		var setQuery = _q[ 1 ];
		var _r = useState( [] );
		var results = _r[ 0 ];
		var setResults = _r[ 1 ];
		var _b = useState( false );
		var busy = _b[ 0 ];
		var setBusy = _b[ 1 ];
		var _e = useState( '' );
		var error = _e[ 0 ];
		var setError = _e[ 1 ];

		function setMeta( patch ) {
			editPost( { meta: patch } );
		}

		function setLocation( la, ln, place, country ) {
			var patch = {};
			patch[ META.lat ] = String( Math.round( la * 1e6 ) / 1e6 );
			patch[ META.lng ] = String( Math.round( ln * 1e6 ) / 1e6 );
			if ( place !== undefined ) {
				patch[ META.place ] = place;
			}
			if ( country !== undefined ) {
				patch[ META.country ] = country;
			}
			setMeta( patch );
		}

		/** Map click / drag: set the pin, then (with Place lookup on) look up the place name. */
		function pick( la, ln ) {
			setLocation( la, ln );
			if ( ! LOOKUP ) {
				return;
			}
			nominatim( 'reverse', { lat: la, lon: ln, zoom: 10 } )
				.then( function ( r ) {
					if ( r && ! r.error ) {
						var patch = {};
						patch[ META.place ] = placeName( r );
						patch[ META.country ] = ( r.address && r.address.country_code ) || '';
						setMeta( patch );
					}
				} )
				.catch( function () {} );
		}

		function search( e ) {
			if ( e ) {
				e.preventDefault();
			}
			if ( ! query.trim() ) {
				return;
			}
			setBusy( true );
			setError( '' );
			nominatim( 'search', { q: query, limit: 5 } )
				.then( function ( list ) {
					setResults( list || [] );
					if ( ! list || ! list.length ) {
						setError( __( 'Nothing found. Try another spelling, or click on the map.', 'trippost' ) );
					}
				} )
				.catch( function () {
					setError( __( 'Search is not available right now. Click on the map instead.', 'trippost' ) );
				} )
				.finally( function () {
					setBusy( false );
				} );
		}

		function clear() {
			var patch = {};
			patch[ META.lat ] = null;
			patch[ META.lng ] = null;
			patch[ META.place ] = null;
			patch[ META.country ] = null;
			setMeta( patch );
		}

		return el(
			Panel,
			{ name: 'trippost-location', title: 'Trippost', className: 'trippost-location-panel' },
			el(
				'div',
				{ style: { marginBottom: '16px' } },
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Odometer (km)', 'trippost' ),
					type: 'number',
					min: 0,
					value: meta[ META.odometer ] || '',
					placeholder: __( 'e.g. 245310', 'trippost' ),
					help: __( 'Optional. Reading at this post; the globe uses it for the real distance.', 'trippost' ),
					onChange: function ( v ) {
						var p = {};
						p[ META.odometer ] = String( v || '' ).replace( /\D/g, '' );
						setMeta( p );
					},
				} )
			),
			el( 'h3', { className: 'trippost-panel-heading', style: { margin: '0 0 8px', fontSize: '11px', fontWeight: 500, textTransform: 'uppercase' } }, __( 'Location', 'trippost' ) ),
			lookupNotice(),
			offBox(),
			! LOOKUP ? null : el(
				'form',
				{ onSubmit: search, className: 'trippost-search' },
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Search a place', 'trippost' ),
					value: query,
					onChange: setQuery,
					placeholder: __( 'e.g. Arusha, Tanzania', 'trippost' ),
				} ),
				el(
					C.Button,
					{ variant: 'secondary', type: 'submit', isBusy: busy, disabled: busy, style: { marginTop: '6px' } },
					__( 'Search', 'trippost' )
				)
			),
			error ? el( 'p', { className: 'description' }, error ) : null,
			results.length
				? el(
						'ul',
						{ className: 'trippost-results' },
						results.map( function ( r ) {
							return el(
								'li',
								{ key: r.place_id },
								el(
									C.Button,
									{
										variant: 'tertiary',
										onClick: function () {
											setLocation( parseFloat( r.lat ), parseFloat( r.lon ), placeName( r ), ( r.address && r.address.country_code ) || '' );
											setResults( [] );
											setQuery( '' );
										},
									},
									r.display_name
								)
							);
						} )
				  )
				: null,
			el( PickerMap, { lat: lat, lng: lng, onPick: pick } ),
			el( 'p', { className: 'description', style: { marginTop: 0 } }, __( 'Click on the map or drag the pin to adjust.', 'trippost' ) ),
			el( C.TextControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Place name', 'trippost' ),
				value: meta[ META.place ] || '',
				onChange: function ( v ) {
					var p = {};
					p[ META.place ] = v;
					setMeta( p );
				},
			} ),
			el(
				'div',
				{ className: 'trippost-coords', style: { marginTop: '8px' } },
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Latitude', 'trippost' ),
					value: meta[ META.lat ] || '',
					onChange: function ( v ) {
						var p = {};
						p[ META.lat ] = v;
						setMeta( p );
					},
				} ),
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Longitude', 'trippost' ),
					value: meta[ META.lng ] || '',
					onChange: function ( v ) {
						var p = {};
						p[ META.lng ] = v;
						setMeta( p );
					},
				} )
			),
			has
				? el(
						C.Button,
						{ variant: 'link', isDestructive: true, onClick: clear, style: { marginTop: '8px' } },
						__( 'Remove location', 'trippost' )
				  )
				: null,
			post.status !== 'publish' && window.tripPostNotify
				? el(
						'div',
						{ style: { marginTop: '12px' } },
						el( C.CheckboxControl, {
							__nextHasNoMarginBottom: true,
							label: __( 'Do not notify followers when published', 'trippost' ),
							checked: !! meta[ META.skip ],
							onChange: function ( v ) {
								var p = {};
								p[ META.skip ] = v;
								setMeta( p );
							},
						} )
				  )
				: null,
			el(
				'div',
				{ style: { marginTop: '16px' } },
				el( C.SelectControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Who can read this post', 'trippost' ),
					value: meta[ META.visibility ] || 'inherit',
					options: [
						{ value: 'inherit', label: __( 'Same as the trip', 'trippost' ) },
						{ value: 'public', label: __( 'Everyone', 'trippost' ) },
						{ value: 'followers', label: __( 'Followers only', 'trippost' ) },
					],
					help: __( 'Followers only: others see the title and photo, not the text or the place.', 'trippost' ),
					onChange: function ( v ) {
						var p = {};
						p[ META.visibility ] = v;
						setMeta( p );
					},
				} )
			)
		);
	}

	wp.plugins.registerPlugin( 'trippost-location', {
		render: function () {
			return el( Fragment, null, el( LocationPanel ) );
		},
		icon: 'location',
	} );

	// Same message at the top of the editor, so it is seen with the panel closed.
	( function () {
		var L = window.tripPostLookup || {};
		if ( ! L.waiting || ! wp.data.dispatch( 'core/notices' ) ) {
			return;
		}
		var text = __( 'TP-location holds a place name:', 'trippost' ) + ' ' + L.waiting + '. ' + __( 'It is not on the map yet, because Place lookup is off.', 'trippost' );
		wp.data.dispatch( 'core/notices' ).createWarningNotice(
			L.canTurn ? text : text + ' ' + __( 'Ask an administrator to switch on Place lookup, or click the place on the map in the Trippost panel.', 'trippost' ),
			{
				id: 'trippost-place-lookup',
				isDismissible: true,
				actions: L.canTurn
					? [
							{ label: __( 'Switch on Place lookup', 'trippost' ), url: L.turnOn },
							{ label: __( 'What does this do?', 'trippost' ), url: L.settings },
					  ]
					: [],
			}
		);
	} )();
} )( window.wp );
