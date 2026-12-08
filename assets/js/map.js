/**
 * Trippost maps: draws route maps from the data that the Route map block
 * embeds (or that the editor fetches). Shared by front end and editor.
 */
( function () {
	'use strict';

	var cfg = window.tripPostConfig || {};
	var L = window.L;
	var STORE_KEY = 'tripPostLayer';
	var GREY = '#8a8a8a';

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	function storedLayer() {
		try {
			return window.localStorage.getItem( STORE_KEY );
		} catch ( e ) {
			return null;
		}
	}

	function storeLayer( key ) {
		try {
			window.localStorage.setItem( STORE_KEY, key );
		} catch ( e ) {}
	}

	var world = null;

	/** The world map in the plugin (TopoJSON), as GeoJSON. Loaded once per page. */
	function loadWorld( url ) {
		if ( ! world ) {
			world = fetch( url )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( topo ) {
					return window.topojson.feature( topo, topo.objects[ Object.keys( topo.objects )[ 0 ] ] );
				} );
		}
		return world;
	}

	/**
	 * The Simple style: land and borders drawn from the plugin's own world map,
	 * on the sea colour of the map box. Loads nothing from other sites.
	 */
	function simpleLayer( l ) {
		var group = L.layerGroup( [], { attribution: l.attribution } );
		var filled = false;
		group.on( 'add', function () {
			var map = group._map;
			if ( ! map ) {
				return;
			}
			if ( ! map.getPane( 'trippostBase' ) ) {
				map.createPane( 'trippostBase' ).style.zIndex = 250; // Above tiles, under the route.
			}
			map.getContainer().classList.add( 'trippost-simple' );
			if ( filled ) {
				return;
			}
			filled = true;
			loadWorld( l.url )
				.then( function ( geo ) {
					group.addLayer(
						L.geoJSON( geo, {
							pane: 'trippostBase',
							interactive: false,
							style: { color: '#bdb6a8', weight: 0.7, fillColor: '#f4f1ea', fillOpacity: 1 },
						} )
					);
				} )
				.catch( function ( e ) {
					filled = false;
					window.console && console.error( 'Trippost world map', e );
				} );
		} );
		group.on( 'remove', function () {
			if ( group._mapToAdd || group._map ) {
				( group._mapToAdd || group._map ).getContainer().classList.remove( 'trippost-simple' );
			}
		} );
		return group;
	}

	/** One map style as a Leaflet layer. */
	function baseLayer( key ) {
		var l = ( cfg.layers || {} )[ key ];
		if ( ! l ) {
			return null;
		}
		if ( l.local ) {
			return simpleLayer( l );
		}
		var tiles = L.tileLayer( l.url, { attribution: l.attribution, maxZoom: l.maxZoom || 18 } );
		return l.labels ? L.layerGroup( [ tiles, L.tileLayer( l.labels, { maxZoom: l.maxZoom || 18 } ) ] ) : tiles;
	}

	/** The style a map starts on: the site's default, or Simple. */
	function defaultKey() {
		return ( cfg.layers || {} )[ cfg.defaultLayer ] ? cfg.defaultLayer : Object.keys( cfg.layers || {} )[ 0 ];
	}

	/** Adds the map styles plus a switcher; remembers the visitor's choice. */
	function addBaseLayers( map ) {
		var layers = {};
		var byName = {};
		Object.keys( cfg.layers || {} ).forEach( function ( key ) {
			var l = cfg.layers[ key ];
			var layer = baseLayer( key );
			layer.wayKey = key;
			layers[ key ] = layer;
			byName[ l.name ] = layer;
		} );

		var start = storedLayer();
		if ( ! layers[ start ] ) {
			start = defaultKey();
		}
		if ( layers[ start ] ) {
			layers[ start ].addTo( map );
		}
		if ( Object.keys( layers ).length > 1 ) {
			L.control.layers( byName, null, { position: 'topright' } ).addTo( map );
		}
		map.on( 'baselayerchange', function ( e ) {
			if ( e.layer.wayKey ) {
				storeLayer( e.layer.wayKey );
			}
		} );
	}

	function formatDate( iso ) {
		try {
			return new Date( iso ).toLocaleDateString( document.documentElement.lang || undefined, {
				year: 'numeric',
				month: 'short',
				day: 'numeric',
			} );
		} catch ( e ) {
			return '';
		}
	}

	function popupHtml( s ) {
		var h = '<div class="trippost-popup">';
		if ( s.thumb ) {
			h += '<a href="' + esc( s.url ) + '"><img src="' + esc( s.thumb ) + '" alt="" loading="lazy"></a>';
		}
		h += '<a class="trippost-popup-title" href="' + esc( s.url ) + '">' + esc( s.title ) + '</a>';
		var meta = [ s.place, formatDate( s.date ) ].filter( Boolean ).join( ' · ' );
		if ( meta ) {
			h += '<div class="trippost-popup-meta">' + esc( meta ) + '</div>';
		}
		return h + '</div>';
	}

	function addLegend( map, trips, groups ) {
		var control = L.control( { position: 'bottomleft' } );
		control.onAdd = function () {
			var box = L.DomUtil.create( 'div', 'trippost-legend' );
			trips.forEach( function ( t ) {
				var b = L.DomUtil.create( 'button', 'trippost-legend-item', box );
				b.type = 'button';
				b.innerHTML = '<span style="background:' + esc( t.color ) + '"></span>' + esc( t.name );
				L.DomEvent.on( b, 'click', function ( e ) {
					L.DomEvent.stop( e );
					var g = groups[ t.id ];
					if ( g ) {
						map.fitBounds( g.getBounds(), { padding: [ 30, 30 ], maxZoom: 10 } );
					}
				} );
			} );
			L.DomEvent.disableClickPropagation( box );
			L.DomEvent.disableScrollPropagation( box );
			return box;
		};
		control.addTo( map );
	}

	/**
	 * Draw a map into el.
	 *
	 * @param {HTMLElement} el
	 * @param {Object} data { mode, steps[], trips[], highlight }
	 * @return {L.Map|null}
	 */
	function render( el, data ) {
		if ( el.wayMap ) {
			el.wayMap.remove();
			el.wayMap = null;
		}
		el.innerHTML = '';
		if ( ! data || ! data.steps || ! data.steps.length ) {
			el.innerHTML = '<div class="trippost-empty">' + esc( ( cfg.i18n || {} ).noSteps ) + '</div>';
			return null;
		}

		var map = L.map( el, { scrollWheelZoom: false, worldCopyJump: true } );
		el.wayMap = map;
		addBaseLayers( map );

		// Scroll-zoom only after a click, so the page still scrolls past the map.
		map.on( 'click', function () {
			map.scrollWheelZoom.enable();
		} );
		map.on( 'mouseout', function () {
			map.scrollWheelZoom.disable();
		} );

		var trips = data.trips || [];
		var colorOf = {};
		trips.forEach( function ( t ) {
			colorOf[ t.id ] = t.color;
		} );

		// Group steps per trip. Outside "all" every step belongs to the one trip shown.
		var groups = {};
		var order = [];
		var single = data.mode !== 'all' && trips.length ? trips[ 0 ].id : null;
		data.steps.forEach( function ( s ) {
			var tid = single;
			if ( tid === null ) {
				tid = 0;
				( s.trips || [] ).some( function ( id ) {
					if ( colorOf[ id ] ) {
						tid = id;
						return true;
					}
					return false;
				} );
			}
			if ( ! groups[ tid ] ) {
				groups[ tid ] = [];
				order.push( tid );
			}
			groups[ tid ].push( s );
		} );

		var hl = data.highlight;
		var isAll = data.mode === 'all';
		var layerGroups = {};
		var bounds = L.latLngBounds( [] );

		order.forEach( function ( tid ) {
			var steps = groups[ tid ];
			var color = colorOf[ tid ] || GREY;
			var g = L.featureGroup();
			var points = steps.map( function ( s ) {
				return [ s.lat, s.lng ];
			} );

			if ( tid && points.length > 1 ) {
				L.polyline( points, { color: '#fff', weight: 6, opacity: hl ? 0.5 : 0.9, interactive: false } ).addTo( g );
				L.polyline( points, { color: color, weight: 3, opacity: hl ? 0.6 : 1, interactive: false } ).addTo( g );
			}
			steps.forEach( function ( s ) {
				if ( hl && hl.id === s.id ) {
					return;
				}
				L.circleMarker( [ s.lat, s.lng ], {
					radius: isAll ? 4 : 6,
					color: '#fff',
					weight: 2,
					fillColor: color,
					fillOpacity: 1,
				} )
					.bindPopup( popupHtml( s ) )
					.bindTooltip( esc( s.title ), { direction: 'top', offset: [ 0, -6 ] } )
					.addTo( g );
			} );
			g.addTo( map );
			layerGroups[ tid ] = g;
			bounds.extend( g.getBounds() );
		} );

		if ( hl ) {
			L.marker( [ hl.lat, hl.lng ] )
				.addTo( map )
				.bindTooltip( esc( hl.place || hl.title ), { permanent: true, direction: 'top', offset: [ -15, -30 ] } );
			map.setView( [ hl.lat, hl.lng ], 7 );
		} else if ( bounds.isValid() ) {
			map.fitBounds( bounds, { padding: [ 30, 30 ], maxZoom: 10 } );
		} else {
			map.setView( [ 20, 0 ], 2 );
		}

		if ( isAll && trips.length > 1 ) {
			addLegend( map, trips, layerGroups );
		}

		// The container may have been sized after Leaflet measured it.
		setTimeout( function () {
			map.invalidateSize();
		}, 200 );
		return map;
	}

	function initAll( root ) {
		var nodes = ( root || document ).querySelectorAll( '.trippost-map[data-trippost]' );
		Array.prototype.forEach.call( nodes, function ( el ) {
			if ( el.wayMap ) {
				return;
			}
			try {
				render( el, JSON.parse( el.getAttribute( 'data-trippost' ) ) );
			} catch ( e ) {
				window.console && console.error( 'Trippost map', e );
			}
		} );
	}

	window.TripPost = { render: render, init: initAll, config: cfg, baseLayer: baseLayer, defaultKey: defaultKey };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			initAll();
		} );
	} else {
		initAll();
	}
} )();
