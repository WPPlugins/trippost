/**
 * Trippost route globe: the journey drawn on a spinning globe.
 *
 * Every element with data-trippost-globe gets its own globe. Route, trips and
 * odometer readings come from /wp-json/trippost/v1/globe; country borders from
 * assets/data/countries.json (Natural Earth). Countries are looked up here,
 * from the borders, for steps that have no country code.
 *
 * The animation runs on a fixed time step, so el.trippostGlobe.seek(t) always
 * gives the same picture: the hook for recording a video frame by frame.
 * el.trippostGlobe also has configure(), pause(), resume(), restart(),
 * record() and renderAt(t); the app drives the globe with these and hears
 * back through the WKWebView message handler "trippostGlobe".
 *
 * Plain ES5, no build step. Needs d3-geo, d3-array and topojson-client.
 */
( function () {
	'use strict';

	var CFG = window.tripPostGlobeConfig || {};
	var T = CFG.i18n || {};
	var R_EARTH = 6371;
	var DEG = 180 / Math.PI;
	var FIXED = 1 / 60;
	// Seconds of spinning globe, then of zooming in to the first step.
	var INTRO = 1.8;
	var ZOOM = 1.1;
	var LOCALE = document.documentElement.lang || 'en-GB';
	var shared = null;

	function getJSON( url ) {
		return fetch( url, { credentials: 'same-origin' } ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( url + ' ' + r.status );
			}
			return r.json();
		} );
	}

	function easeOut( t ) {
		return --t * t * t + 1;
	}
	function el( tag, cls, html ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( html ) {
			e.innerHTML = html;
		}
		return e;
	}
	function esc( s ) {
		return String( s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	/* ---------- data, shared by all globes on the page ---------- */

	function load() {
		if ( ! shared ) {
			shared = Promise.all( [ getJSON( CFG.dataUrl ), getJSON( CFG.topoUrl ) ] ).then( function ( r ) {
				return prepare( r[ 0 ], r[ 1 ] );
			} );
		}
		return shared;
	}

	function prepare( data, topo ) {
		var obj = topo.objects[ Object.keys( topo.objects )[ 0 ] ];
		var land = topojson.feature( topo, obj );
		var borders = topojson.mesh( topo, obj, function ( a, b ) {
			return a !== b;
		} );
		var byCC = {};
		var names = {};
		var anchor = {};
		var biggest = {};
		land.features.forEach( function ( f ) {
			var c = f.properties.cc;
			( byCC[ c ] = byCC[ c ] || [] ).push( f );
			names[ c ] = names[ c ] || f.properties.name;
			f.bounds = d3.geoBounds( f );
			// Label spot: the middle of the largest part of the country.
			( f.geometry.type === 'MultiPolygon' ? f.geometry.coordinates : [ f.geometry.coordinates ] ).forEach( function ( poly ) {
				var part = { type: 'Polygon', coordinates: poly };
				var area = d3.geoArea( part );
				if ( area < 2 * Math.PI && ( ! biggest[ c ] || area > biggest[ c ] ) ) {
					biggest[ c ] = area;
					anchor[ c ] = d3.geoCentroid( part );
				}
			} );
		} );
		// A fixed star field, so every frame of a video looks the same.
		var stars = [];
		var seed = 7;
		function rnd() {
			seed = ( seed * 16807 ) % 2147483647;
			return seed / 2147483647;
		}
		for ( var n = 0; n < 160; n++ ) {
			stars.push( [ rnd(), rnd(), 0.3 + rnd() * 0.9, 0.25 + rnd() * 0.6 ] );
		}

		function countryAt( ln, la ) {
			var ll = [ ln, la ];
			for ( var i = 0; i < land.features.length; i++ ) {
				var f = land.features[ i ];
				var b = f.bounds;
				var inBox = b[ 0 ][ 0 ] > b[ 1 ][ 0 ] || ( ln >= b[ 0 ][ 0 ] - 0.5 && ln <= b[ 1 ][ 0 ] + 0.5 && la >= b[ 0 ][ 1 ] - 0.5 && la <= b[ 1 ][ 1 ] + 0.5 );
				if ( inBox && d3.geoContains( f, ll ) ) {
					return f.properties.cc;
				}
			}
			return '';
		}
		// Coast, lake or border points can fall just outside the simplified borders.
		function countryNear( ln, la ) {
			var c = countryAt( ln, la );
			var steps = [ 0.05, 0.15, 0.35 ];
			for ( var s = 0; ! c && s < steps.length; s++ ) {
				for ( var a = 0; ! c && a < 8; a++ ) {
					c = countryAt( ln + steps[ s ] * Math.cos( a * Math.PI / 4 ), la + steps[ s ] * Math.sin( a * Math.PI / 4 ) );
				}
			}
			return c;
		}

		var tripById = {};
		( data.trips || [] ).forEach( function ( t ) {
			tripById[ t.id ] = t;
		} );
		var points = ( data.points || [] ).map( function ( p ) {
			var c = p.c && byCC[ p.c ] ? p.c : countryNear( p.ln, p.la );
			return { d: p.d, la: p.la, ln: p.ln, t: p.t, c: c, n: p.n };
		} );

		return {
			site: data.site || '',
			points: points,
			trips: data.trips || [],
			tripById: tripById,
			odometer: ( data.odometer || [] ).slice().sort( function ( a, b ) {
				return a.d < b.d ? -1 : a.d > b.d ? 1 : 0;
			} ),
			land: land,
			borders: borders,
			byCC: byCC,
			names: names,
			anchor: anchor,
			stars: stars,
			graticule: d3.geoGraticule10(),
		};
	}

	/* ---------- one globe ---------- */

	function Globe( root, opts ) {
		this.root = root;
		this.opts = opts;
		this.playing = false;
		this.M = null;
		this.S = null;
		this.W = 0;
		this.H = 0;
		this.DPR = 1;
		this.raw = '';
		this.buildDom();
	}

	Globe.prototype.buildDom = function () {
		var o = this.opts;
		var r = this.root;
		r.innerHTML = '';
		this.wrap = el( 'div', 'tpg-wrap' );
		this.stage = el( 'div', 'tpg-stage' );
		this.cv = el( 'canvas' );
		this.ctx = this.cv.getContext( '2d' );
		this.stage.appendChild( this.cv );
		this.stage.insertAdjacentHTML(
			'beforeend',
			'<div class="tpg-hud"><div class="tpg-top"><div><div class="tpg-brand"></div><div class="tpg-trip"></div></div><div class="tpg-date"></div></div>' +
				'<div class="tpg-bottom"><div class="tpg-flagwrap"><div class="tpg-flags"></div></div>' +
				'<div class="tpg-stats"><div class="tpg-stat"><b class="tpg-km">0</b><span>' + esc( T.km ) + '</span></div>' +
				'<div class="tpg-stat"><b class="tpg-nc">0</b><span>' + esc( T.countries ) + '</span></div></div></div></div>' +
				'<div class="tpg-tag"></div><div class="tpg-empty" hidden></div>' +
				'<button type="button" class="tpg-big" hidden aria-label="' + esc( T.play ) + '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg></button>'
		);
		this.wrap.appendChild( this.stage );
		r.appendChild( this.wrap );
		this.q = function ( c ) {
			return r.querySelector( '.tpg-' + c );
		};
		this.q( 'empty' ).textContent = T.loading || '';
		this.q( 'empty' ).hidden = false;

		var self = this;
		this.q( 'big' ).addEventListener( 'click', function () {
			self.toggle();
		} );

		if ( o.controls ) {
			var f = el( 'form', 'tpg-controls' );
			f.innerHTML =
				'<div class="tpg-field tpg-wide"><label>' + esc( T.trip ) + '</label><select name="preset"></select></div>' +
				'<div class="tpg-field"><label>' + esc( T.from ) + '</label><input type="date" name="from"></div>' +
				'<div class="tpg-field"><label>' + esc( T.to ) + '</label><input type="date" name="to"></div>' +
				'<div class="tpg-field"><label>' + esc( T.speed ) + '</label><select name="speed"><option value="0.5">' + esc( T.slow ) + '</option><option value="1">' + esc( T.normal ) + '</option><option value="2">' + esc( T.fast ) + '</option></select></div>' +
				'<div class="tpg-field"><label>' + esc( T.camera ) + '</label><select name="camera"><option value="follow">' + esc( T.follow ) + '</option><option value="wide">' + esc( T.wide ) + '</option></select></div>' +
				'<div class="tpg-field"><label>' + esc( T.format ) + '</label><select name="format"><option value="16:9">16:9</option><option value="9:16">9:16 Reels</option><option value="4:5">4:5 Feed</option></select></div>' +
				'<button type="submit" class="tpg-primary">' + esc( T.play ) + '</button><button type="button" class="tpg-pause">' + esc( T.pause ) + '</button>';
			r.appendChild( f );
			this.form = f;
		}
	};

	Globe.prototype.init = function ( G ) {
		var self = this;
		var o = this.opts;
		this.G = G;
		this.projection = d3.geoOrthographic().clipAngle( 90 ).precision( 0.4 );
		this.path = d3.geoPath( this.projection, this.ctx );
		this.q( 'brand' ).textContent = o.brand || G.site;

		if ( G.points.length < 2 ) {
			this.q( 'empty' ).textContent = T.empty || '';
			this.layout();
			return;
		}
		var first = G.points[ 0 ].d;
		var last = G.points[ G.points.length - 1 ].d;
		this.presets = [ { id: 0, name: T.wholeJourney, from: first, to: last } ].concat(
			G.trips
				.slice()
				.sort( function ( a, b ) {
					return a.from < b.from ? 1 : -1;
				} )
				.map( function ( t ) {
					return { id: t.id, name: t.name, from: t.from, to: t.to };
				} )
		);
		var start = this.presets[ 0 ];
		for ( var i = 0; i < this.presets.length; i++ ) {
			if ( o.trip && this.presets[ i ].id === o.trip ) {
				start = this.presets[ i ];
			}
		}
		this.sel = {
			from: o.from || start.from,
			to: o.to || start.to,
			speed: o.speed || 1,
			camera: o.camera,
			format: o.format,
		};

		if ( this.form ) {
			var f = this.form;
			f.preset.innerHTML = this.presets
				.map( function ( p, n ) {
					return '<option value="' + n + '">' + esc( p.name ) + '</option>';
				} )
				.join( '' );
			f.preset.value = String( this.presets.indexOf( start ) );
			f.from.value = this.sel.from;
			f.to.value = this.sel.to;
			f.speed.value = String( this.sel.speed );
			f.camera.value = this.sel.camera;
			if ( 'fill' === o.format ) {
				f.format.parentNode.hidden = true;
			} else {
				f.format.value = this.sel.format;
			}
			var read = function () {
				self.sel.from = f.from.value;
				self.sel.to = f.to.value;
				self.sel.speed = +f.speed.value;
				self.sel.camera = f.camera.value;
				if ( 'fill' !== o.format ) {
					self.sel.format = f.format.value;
				}
			};
			f.addEventListener( 'submit', function ( e ) {
				e.preventDefault();
				read();
				self.start();
			} );
			f.preset.addEventListener( 'change', function () {
				var p = self.presets[ +f.preset.value ];
				f.from.value = p.from;
				f.to.value = p.to;
				read();
				self.start();
			} );
			f.camera.addEventListener( 'change', function () {
				read();
				self.start();
			} );
			f.speed.addEventListener( 'change', read );
			f.format.addEventListener( 'change', function () {
				read();
				self.layout();
			} );
			f.querySelector( '.tpg-pause' ).addEventListener( 'click', function () {
				self.toggle();
			} );
		}

		this.layout();
		if ( window.ResizeObserver ) {
			new ResizeObserver( function () {
				self.layout();
			} ).observe( this.root );
		}
		// Format "fill" follows the window height, which the observer above does not see.
		window.addEventListener( 'resize', function () {
			self.layout();
		} );

		this.M = this.buildModel();
		this.q( 'empty' ).hidden = !! this.M;
		if ( ! this.M ) {
			this.q( 'empty' ).textContent = T.empty || '';
			return;
		}
		this.reset();

		if ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
			this.seek( this.M.total );
			this.showBig( true );
			return;
		}
		this.frame();
		if ( ! o.autoplay ) {
			this.showBig( true );
			return;
		}
		// Start when the globe scrolls into view.
		if ( window.IntersectionObserver ) {
			var io = new IntersectionObserver(
				function ( entries ) {
					if ( entries[ 0 ].isIntersecting ) {
						io.disconnect();
						self.play();
					}
				},
				{ threshold: 0.35 }
			);
			io.observe( this.stage );
		} else {
			this.play();
		}
	};

	Globe.prototype.label = function () {
		var s = this.sel;
		for ( var i = 1; i < this.presets.length; i++ ) {
			var p = this.presets[ i ];
			if ( p.from === s.from && p.to === s.to ) {
				var short = p.name.replace( /^\d{4}( \d{4})? /, '' );
				return { label: short, title: short || p.name };
			}
		}
		var w = this.presets[ 0 ];
		return { label: '', title: w.from === s.from && w.to === s.to ? w.name : T.ourJourney };
	};

	Globe.prototype.tripName = function ( id ) {
		var t = this.G.tripById[ id ];
		return t ? t.name.replace( /^\d{4}( \d{4})? /, '' ) : '';
	};

	/* ---------- route model ---------- */

	/**
	 * Odometer: the real distance between two readings is spread over the legs
	 * that end in that period. Only those legs count for the km counter: a
	 * straight line where nobody wrote down a reading says little about the
	 * distance really travelled. Leg i runs from points[i] to points[i + 1].
	 */
	function driven( G ) {
		if ( G.drive ) {
			return G.drive;
		}
		var P = G.points;
		var km = [];
		var drive = [];
		for ( var i = 1; i < P.length; i++ ) {
			km.push( d3.geoDistance( [ P[ i - 1 ].ln, P[ i - 1 ].la ], [ P[ i ].ln, P[ i ].la ] ) * R_EARTH );
			drive.push( 0 );
		}
		var reads = G.odometer;
		for ( var k = 1; k < reads.length; k++ ) {
			var r1 = reads[ k - 1 ];
			var r2 = reads[ k ];
			if ( r2.km <= r1.km ) {
				continue;
			}
			var span = [];
			var straight = 0;
			for ( var n = 0; n < km.length; n++ ) {
				if ( P[ n + 1 ].d > r1.d && P[ n + 1 ].d <= r2.d ) {
					span.push( n );
					straight += km[ n ];
				}
			}
			if ( straight <= 0 ) {
				continue;
			}
			span.forEach( function ( m ) {
				drive[ m ] = km[ m ] * ( r2.km - r1.km ) / straight;
			} );
		}
		G.drive = drive;
		return drive;
	}

	Globe.prototype.buildModel = function () {
		var s = this.sel;
		var G = this.G;
		var pts = G.points.filter( function ( p ) {
			return p.d >= s.from && p.d <= s.to;
		} );
		if ( pts.length < 2 ) {
			return null;
		}
		var legs = [];
		for ( var i = 1; i < pts.length; i++ ) {
			var a = pts[ i - 1 ];
			var b = pts[ i ];
			var A = [ a.ln, a.la ];
			var B = [ b.ln, b.la ];
			var rad = d3.geoDistance( A, B );
			var km = rad * R_EARTH;
			// Every leg is route, also the one from the end of one trip to the
			// start of the next: several trips make one connected line.
			legs.push( { a: a, b: b, A: A, B: B, km: km, drive: 0, link: a.t !== b.t, interp: d3.geoInterpolate( A, B ) } );
		}
		// Kilometres driven per leg, worked out once on the whole route, so a
		// single trip shows its own part and nothing from the trips around it.
		var D = driven( G );
		var first = G.points.indexOf( pts[ 0 ] );
		legs.forEach( function ( l, n ) {
			l.drive = D[ first + n ] || 0;
			if ( l.drive > 0 ) {
				l.km = l.drive;
			}
		} );
		// Time per leg, in seconds at normal speed. A long link between two
		// trips gets no more time than a long day on the road.
		var w = legs.map( function ( l ) {
			var s = Math.max( 0.22, Math.sqrt( l.km ) / 22 );
			return l.link ? Math.min( 1.6, s ) : s;
		} );
		var travel = Math.min( 48, Math.max( 12, legs.length * 0.33 ) );
		var sum = w.reduce( function ( x, y ) {
			return x + y;
		}, 0 );
		var t = 0;
		legs.forEach( function ( l, n ) {
			l.t0 = t;
			l.dur = ( w[ n ] / sum ) * travel;
			t += l.dur;
		} );

		var mp = { type: 'MultiPoint', coordinates: pts.map( function ( p ) {
			return [ p.ln, p.la ];
		} ) };
		var center = d3.geoCentroid( mp );
		var spread = d3.max( mp.coordinates, function ( c ) {
			return d3.geoDistance( center, c );
		} ) * DEG;
		var overR = Math.min( 95, spread + 10 );
		var names = this.label();
		var totalKm = 0;
		var firstDrive = -1;
		legs.forEach( function ( l, n ) {
			totalKm += l.drive;
			if ( l.drive > 0 && firstDrive < 0 ) {
				firstDrive = n;
			}
		} );
		return {
			pts: pts,
			legs: legs,
			label: names.label,
			title: names.title,
			center: center,
			overR: overR,
			introR: Math.max( overR, 70 ),
			followR: Math.min( overR, 'wide' === s.camera ? 95 : 18 ),
			INTRO: INTRO,
			ZOOM: ZOOM,
			TRAVEL: travel,
			OUTRO: 3.5,
			total: INTRO + ZOOM + travel + 3.5,
			totalKm: totalKm,
			firstDrive: firstDrive,
			ghost: legs.map( function ( l ) {
				return [ l.A, l.B ];
			} ),
		};
	};

	/* ---------- simulation ---------- */

	Globe.prototype.reset = function () {
		var M = this.M;
		this.S = { t: 0, cam: M ? M.center.slice() : [ 20, 10 ], camR: M ? M.introR : 90, spin: -45, visited: [], seen: {}, cur: '', curAt: -1, head: null };
		this.q( 'flags' ).innerHTML = '';
		this.q( 'tag' ).classList.remove( 'is-shown' );
		this.tagFor = '';
	};

	Globe.prototype.legAt = function ( tt ) {
		var L = this.M.legs;
		var lo = 0;
		var hi = L.length - 1;
		while ( lo < hi ) {
			var mid = ( lo + hi + 1 ) >> 1;
			if ( L[ mid ].t0 <= tt ) {
				lo = mid;
			} else {
				hi = mid - 1;
			}
		}
		var l = L[ lo ];
		var p = Math.min( 1, Math.max( 0, ( tt - l.t0 ) / l.dur ) );
		return { i: lo, l: l, p: p };
	};

	Globe.prototype.visit = function ( c, t ) {
		var S = this.S;
		if ( ! c || S.seen[ c ] !== undefined ) {
			return;
		}
		S.seen[ c ] = t;
		S.visited.push( c );
		var name = this.G.names[ c ] || c.toUpperCase();
		var src = CFG.flagsUrl + c + '.svg';
		var img = el( 'img' );
		img.src = src;
		img.alt = name;
		img.title = name;
		this.q( 'flags' ).appendChild( img );
	};

	/** The country the route is in now; its flag and name go on the map. */
	Globe.prototype.here = function ( c, t ) {
		var S = this.S;
		c = c || '';
		if ( c !== S.cur ) {
			S.cur = c;
			S.curAt = t;
		}
	};

	Globe.prototype.towards = function ( target, r, dt, kc, kr ) {
		var S = this.S;
		S.cam = d3.geoInterpolate( S.cam, target )( 1 - Math.exp( -kc * dt ) );
		var b = 1 - Math.exp( -kr * dt );
		S.camR = Math.exp( Math.log( S.camR ) + ( Math.log( r ) - Math.log( S.camR ) ) * b );
	};

	// Whole-route camera: stay near the middle, drift a little towards the head.
	Globe.prototype.camTarget = function ( head ) {
		var M = this.M;
		return M.followR >= M.overR ? d3.geoInterpolate( M.center, head )( 0.35 ) : head;
	};

	Globe.prototype.step = function ( dt ) {
		var S = this.S;
		var M = this.M;
		S.t += dt;
		var t = S.t;
		var j;
		if ( t < M.INTRO ) {
			var k = easeOut( t / M.INTRO );
			S.cam = [ M.center[ 0 ] + S.spin * ( 1 - k ), M.center[ 1 ] * k ];
			S.camR = M.introR;
		} else if ( t < M.INTRO + M.ZOOM ) {
			this.towards( this.camTarget( M.legs[ 0 ].A ), M.followR, dt, 3, 3 );
			if ( t - dt < M.INTRO ) {
				this.visit( M.pts[ 0 ].c, t );
			}
			this.here( M.pts[ 0 ].c, t );
		} else if ( t < M.INTRO + M.ZOOM + M.TRAVEL ) {
			var h = this.legAt( t - M.INTRO - M.ZOOM );
			for ( j = 0; j < h.i; j++ ) {
				this.visit( M.legs[ j ].b.c, t );
			}
			if ( h.p >= 1 ) {
				this.visit( h.l.b.c, t );
			}
			// In the air on a flight home: no country.
			this.here( h.p >= 1 ? h.l.b.c : h.l.a.c, t );
			this.towards( this.camTarget( h.l.interp( h.p ) ), M.followR, dt, 1.4, 1.6 );
		} else {
			for ( j = 0; j < M.legs.length; j++ ) {
				this.visit( M.legs[ j ].b.c, t );
			}
			this.towards( M.center, M.overR, dt, 1.6, 1.3 );
			this.here( '', t );
		}
	};

	/* ---------- drawing ---------- */

	Globe.prototype.frame = function () {
		var M = this.M;
		var S = this.S;
		var G = this.G;
		var ctx = this.ctx;
		var path = this.path;
		var W = this.W;
		var H = this.H;
		var t = S.t;
		var self = this;
		if ( ! W ) {
			return;
		}
		var minD = Math.min( W, H );
		var r = Math.min( S.camR, 90 ) / DEG;
		var scale = ( minD * 0.42 ) / Math.max( Math.sin( r ), 0.025 );
		this.projection.scale( scale ).translate( [ W / 2, H * 0.47 ] ).rotate( [ -S.cam[ 0 ], -S.cam[ 1 ], 0 ] );
		var cx = W / 2;
		var cy = H * 0.47;

		ctx.setTransform( this.DPR, 0, 0, this.DPR, 0, 0 );
		ctx.fillStyle = '#05080f';
		ctx.fillRect( 0, 0, W, H );
		G.stars.forEach( function ( s ) {
			ctx.fillStyle = 'rgba(255,255,255,' + s[ 3 ] + ')';
			ctx.fillRect( s[ 0 ] * W, s[ 1 ] * H, s[ 2 ], s[ 2 ] );
		} );

		// Atmosphere.
		var g = ctx.createRadialGradient( cx, cy, scale * 0.97, cx, cy, scale * 1.16 );
		g.addColorStop( 0, 'rgba(80,160,255,0.65)' );
		g.addColorStop( 0.35, 'rgba(60,130,240,0.22)' );
		g.addColorStop( 1, 'rgba(40,100,220,0)' );
		ctx.fillStyle = g;
		ctx.beginPath();
		ctx.arc( cx, cy, scale * 1.16, 0, 7 );
		ctx.fill();

		var o = ctx.createRadialGradient( cx - scale * 0.3, cy - scale * 0.35, scale * 0.05, cx, cy, scale );
		o.addColorStop( 0, '#3f8fd6' );
		o.addColorStop( 0.7, '#1f5d9e' );
		o.addColorStop( 1, '#163f72' );
		ctx.beginPath();
		path( { type: 'Sphere' } );
		ctx.fillStyle = o;
		ctx.fill();

		ctx.beginPath();
		path( G.graticule );
		ctx.strokeStyle = 'rgba(255,255,255,0.07)';
		ctx.lineWidth = 0.6;
		ctx.stroke();
		ctx.beginPath();
		path( G.land );
		ctx.fillStyle = '#d9cc9c';
		ctx.fill();

		S.visited.forEach( function ( c ) {
			var tv = S.seen[ c ];
			var a = Math.min( 1, ( t - tv ) / 0.9 );
			var flash = Math.max( 0, 1 - ( t - tv ) / 0.9 );
			ctx.beginPath();
			( G.byCC[ c ] || [] ).forEach( function ( f ) {
				path( f );
			} );
			ctx.fillStyle = 'rgba(255,190,30,' + ( 0.6 * a + 0.3 * flash ) + ')';
			ctx.fill();
		} );
		ctx.beginPath();
		path( G.borders );
		ctx.strokeStyle = 'rgba(90,75,45,0.4)';
		ctx.lineWidth = 0.7;
		ctx.stroke();

		// Light from the top left, shade towards the edge.
		var sh = ctx.createRadialGradient( cx - scale * 0.35, cy - scale * 0.4, scale * 0.2, cx, cy, scale * 1.02 );
		sh.addColorStop( 0, 'rgba(255,255,240,0.10)' );
		sh.addColorStop( 0.6, 'rgba(0,10,30,0)' );
		sh.addColorStop( 1, 'rgba(0,10,40,0.38)' );
		ctx.beginPath();
		path( { type: 'Sphere' } );
		ctx.fillStyle = sh;
		ctx.fill();

		ctx.beginPath();
		path( { type: 'MultiLineString', coordinates: M.ghost } );
		ctx.setLineDash( [ 3, 4 ] );
		ctx.strokeStyle = 'rgba(255,255,255,0.45)';
		ctx.lineWidth = 1.2;
		ctx.stroke();
		ctx.setLineDash( [] );

		var tt = t - M.INTRO - M.ZOOM;
		var lines = [];
		// No odometer readings in this selection: no km counter at all.
		this.q( 'km' ).parentNode.hidden = M.firstDrive < 0;
		var headPos = null;
		var tripEl = this.q( 'trip' );
		var dateEl = this.q( 'date' );
		if ( tt > 0 ) {
			var done = tt >= M.TRAVEL;
			var h = done ? { i: M.legs.length - 1, l: M.legs[ M.legs.length - 1 ], p: 1 } : this.legAt( tt );
			var j;
			var km = 0;
			for ( j = 0; j < h.i; j++ ) {
				lines.push( [ M.legs[ j ].A, M.legs[ j ].B ] );
				km += M.legs[ j ].drive;
			}
			headPos = h.l.interp( h.p );
			lines.push( [ h.l.A, headPos ] );
			km += h.l.drive * h.p;
			// Before the first reading there is nothing to count yet.
			this.q( 'km' ).textContent = h.i < M.firstDrive || ( h.i === M.firstDrive && h.p === 0 ) ? '–' : Math.round( km ).toLocaleString( LOCALE );
			this.raw = lerpDate( h.l.a.d, h.l.b.d, h.p );
			dateEl.textContent = fmtDate( this.raw );
			tripEl.textContent = done ? M.title : M.label || this.tripName( h.p < 0.5 ? h.l.a.t : h.l.b.t );
		} else {
			this.raw = '';
			this.q( 'km' ).textContent = M.firstDrive === 0 ? '0' : '–';
			dateEl.textContent = fmtDate( M.pts[ 0 ].d ) + ' – ' + fmtDate( M.pts[ M.pts.length - 1 ].d );
			tripEl.textContent = M.title;
		}
		this.q( 'nc' ).textContent = S.visited.length;

		var mls = { type: 'MultiLineString', coordinates: lines };
		ctx.lineJoin = 'round';
		ctx.lineCap = 'round';
		ctx.beginPath();
		path( mls );
		ctx.strokeStyle = 'rgba(255,255,255,0.9)';
		ctx.lineWidth = 5.2;
		ctx.stroke();
		ctx.beginPath();
		path( mls );
		ctx.strokeStyle = '#e3342f';
		ctx.lineWidth = 2.8;
		ctx.stroke();

		var centerLL = this.projection.invert( [ cx, cy ] );
		if ( this.raw ) {
			M.pts.forEach( function ( p ) {
				if ( p.d > self.raw ) {
					return;
				}
				var ll = [ p.ln, p.la ];
				if ( d3.geoDistance( ll, centerLL ) > 1.5 ) {
					return;
				}
				var xy = self.projection( ll );
				ctx.beginPath();
				ctx.arc( xy[ 0 ], xy[ 1 ], 2.4, 0, 7 );
				ctx.fillStyle = '#ffffff';
				ctx.fill();
				ctx.lineWidth = 1.2;
				ctx.strokeStyle = '#e3342f';
				ctx.stroke();
			} );
		}
		if ( headPos && tt < M.TRAVEL && d3.geoDistance( headPos, centerLL ) < 1.5 ) {
			var xy = this.projection( headPos );
			var pulse = ( t * 1.3 ) % 1;
			ctx.beginPath();
			ctx.arc( xy[ 0 ], xy[ 1 ], 5 + pulse * 16, 0, 7 );
			ctx.strokeStyle = 'rgba(227,52,47,' + 0.85 * ( 1 - pulse ) + ')';
			ctx.lineWidth = 2;
			ctx.stroke();
			ctx.beginPath();
			ctx.arc( xy[ 0 ], xy[ 1 ], 5.5, 0, 7 );
			ctx.fillStyle = '#e3342f';
			ctx.fill();
			ctx.lineWidth = 2.2;
			ctx.strokeStyle = '#ffffff';
			ctx.stroke();
		}
		ctx.beginPath();
		path( { type: 'Sphere' } );
		ctx.strokeStyle = 'rgba(160,210,255,0.55)';
		ctx.lineWidth = 1;
		ctx.stroke();

		// Dark haze behind the texts at the top and bottom.
		var top = ctx.createLinearGradient( 0, 0, 0, H * 0.2 );
		top.addColorStop( 0, 'rgba(5,8,15,0.7)' );
		top.addColorStop( 1, 'rgba(5,8,15,0)' );
		ctx.fillStyle = top;
		ctx.fillRect( 0, 0, W, H * 0.2 );
		var bot = ctx.createLinearGradient( 0, H * 0.7, 0, H );
		bot.addColorStop( 0, 'rgba(5,8,15,0)' );
		bot.addColorStop( 1, 'rgba(5,8,15,0.75)' );
		ctx.fillStyle = bot;
		ctx.fillRect( 0, H * 0.7, W, H * 0.3 );

		this.placeTag( headPos && tt < M.TRAVEL ? headPos : null, centerLL );
	};

	/**
	 * Flag and name of the current country, on the map: on the country itself
	 * when its middle is in view, otherwise just above the route's head.
	 */
	Globe.prototype.placeTag = function ( head, centerLL ) {
		var S = this.S;
		var G = this.G;
		var tag = this.q( 'tag' );
		var c = S.cur;
		if ( ! c ) {
			tag.classList.remove( 'is-shown' );
			this.root.style.setProperty( '--tpg-tag', '0' );
			return;
		}
		if ( this.tagFor !== c ) {
			this.tagFor = c;
			var name = G.names[ c ] || c.toUpperCase();
			tag.innerHTML = '<img src="' + esc( CFG.flagsUrl + c + '.svg' ) + '" alt=""><span>' + esc( name ) + '</span>';
		}
		var W = this.W;
		var H = this.H;
		var mx = W * 0.1;
		var my = H * 0.14;
		var a = G.anchor[ c ];
		var xy = null;
		if ( a && d3.geoDistance( a, centerLL ) < 1.35 ) {
			xy = this.projection( a );
			if ( xy[ 0 ] < mx || xy[ 0 ] > W - mx || xy[ 1 ] < my || xy[ 1 ] > H - my ) {
				xy = null;
			}
		}
		var hp = head ? this.projection( head ) : null;
		if ( ! xy && hp ) {
			xy = [ hp[ 0 ], hp[ 1 ] - 34 ];
		}
		if ( ! xy ) {
			tag.classList.remove( 'is-shown' );
			this.root.style.setProperty( '--tpg-tag', '0' );
			return;
		}
		// Keep the head of the route visible.
		if ( hp && Math.abs( xy[ 0 ] - hp[ 0 ] ) < 70 && Math.abs( xy[ 1 ] - hp[ 1 ] ) < 22 ) {
			xy = [ xy[ 0 ], hp[ 1 ] - 34 ];
		}
		xy = [ Math.max( mx, Math.min( W - mx, xy[ 0 ] ) ), Math.max( my, Math.min( H - my, xy[ 1 ] ) ) ];
		tag.style.transform = 'translate(' + xy[ 0 ].toFixed( 1 ) + 'px,' + xy[ 1 ].toFixed( 1 ) + 'px) translate(-50%,-50%)';
		tag.classList.add( 'is-shown' );
		// In a video there are no CSS transitions: fade in by time.
		this.root.style.setProperty( '--tpg-tag', String( Math.min( 1, Math.max( 0, ( S.t - S.curAt ) / 0.35 ) ) ) );
	};

	function lerpDate( a, b, p ) {
		var ta = +new Date( a );
		var tb = +new Date( b );
		return new Date( ta + ( tb - ta ) * p ).toISOString().slice( 0, 10 );
	}
	function fmtDate( d ) {
		return new Date( d + 'T12:00:00Z' ).toLocaleDateString( LOCALE, { month: 'short', year: 'numeric', timeZone: 'UTC' } );
	}

	/* ---------- size ---------- */

	Globe.prototype.layout = function () {
		var fmt = this.sel ? this.sel.format : this.opts.format;
		var bw = this.root.getBoundingClientRect().width;
		var w;
		var h;
		if ( 'fill' === fmt ) {
			w = bw;
			h = Math.max( 240, window.innerHeight - ( this.form ? this.form.offsetHeight + 12 : 0 ) );
		} else {
			var ar = ( fmt || '16:9' ).split( ':' ).map( Number );
			var maxH = Math.max( 320, window.innerHeight * 0.85 );
			w = bw;
			h = ( w * ar[ 1 ] ) / ar[ 0 ];
			if ( h > maxH ) {
				h = maxH;
				w = ( h * ar[ 0 ] ) / ar[ 1 ];
			}
		}
		w = Math.max( 200, Math.floor( w ) );
		h = Math.floor( h );
		if ( w === this.W && h === this.H ) {
			return;
		}
		var st = this.stage;
		st.style.width = w + 'px';
		st.style.height = h + 'px';
		this.W = w;
		this.H = h;
		this.DPR = Math.min( this.recording ? 3 : 2, window.devicePixelRatio || 1 );
		this.cv.width = w * this.DPR;
		this.cv.height = h * this.DPR;
		var u = Math.min( w, h ) / 100; // Type scales with the frame, like a video.
		st.style.setProperty( '--tpg-s', Math.max( 9, u * 2.4 ) + 'px' );
		st.style.setProperty( '--tpg-m', Math.max( 12, u * 3.6 ) + 'px' );
		st.style.setProperty( '--tpg-l', Math.max( 14, u * 4 ) + 'px' );
		st.style.setProperty( '--tpg-xl', Math.max( 22, u * 8.5 ) + 'px' );
		if ( this.M && this.S ) {
			this.frame();
		}
	};

	/* ---------- playback ---------- */

	Globe.prototype.tick = function ( now ) {
		if ( ! this.playing ) {
			return;
		}
		var dt = Math.min( 0.1, ( now - this.last ) / 1000 ) * ( this.sel.speed || 1 );
		this.last = now;
		while ( dt > 1e-6 ) {
			var s = Math.min( FIXED, dt );
			this.step( s );
			dt -= s;
		}
		this.frame();
		if ( this.S.t >= this.M.total ) {
			this.playing = false;
			this.setButtons( T.replay, T.pause );
			this.showBig( true );
			this.emit();
			return;
		}
		var self = this;
		requestAnimationFrame( function ( n ) {
			self.tick( n );
		} );
	};

	Globe.prototype.play = function () {
		var self = this;
		this.playing = true;
		this.showBig( false );
		this.emit();
		this.last = performance.now();
		requestAnimationFrame( function ( n ) {
			self.tick( n );
		} );
	};

	Globe.prototype.start = function () {
		this.playing = false;
		this.M = this.buildModel();
		this.q( 'empty' ).hidden = !! this.M;
		if ( ! this.M ) {
			this.q( 'empty' ).textContent = T.empty || '';
			this.ctx.clearRect( 0, 0, this.cv.width, this.cv.height );
			this.emit();
			return;
		}
		this.reset();
		this.setButtons( T.restart, T.pause );
		this.play();
	};

	/**
	 * Change what is shown, for an outside player such as the app.
	 * o: trip (preset id, 0 = whole journey), from, to (Y-m-d), speed, camera, play (default true).
	 */
	Globe.prototype.configure = function ( o ) {
		if ( ! this.presets ) {
			return false;
		}
		o = o || {};
		var s = this.sel;
		if ( o.trip !== undefined && o.trip !== null ) {
			for ( var i = 0; i < this.presets.length; i++ ) {
				if ( this.presets[ i ].id === +o.trip ) {
					s.from = this.presets[ i ].from;
					s.to = this.presets[ i ].to;
				}
			}
		}
		var day = /^\d{4}-\d{2}-\d{2}$/;
		if ( day.test( o.from || '' ) ) {
			s.from = o.from;
		}
		if ( day.test( o.to || '' ) ) {
			s.to = o.to;
		}
		if ( +o.speed > 0 ) {
			s.speed = +o.speed;
		}
		if ( 'wide' === o.camera || 'follow' === o.camera ) {
			s.camera = o.camera;
		}
		if ( this.form ) {
			this.form.from.value = s.from;
			this.form.to.value = s.to;
			this.form.speed.value = String( s.speed );
			this.form.camera.value = s.camera;
		}
		if ( false === o.play ) {
			this.playing = false;
			this.M = this.buildModel();
			this.q( 'empty' ).hidden = !! this.M;
			if ( this.M ) {
				this.reset();
				this.frame();
				this.showBig( true );
			} else {
				this.q( 'empty' ).textContent = T.empty || '';
				this.ctx.clearRect( 0, 0, this.cv.width, this.cv.height );
			}
			this.emit();
		} else {
			this.start();
		}
		return !! this.M;
	};

	/** Video mode: no CSS animation, sharper canvas. */
	Globe.prototype.record = function ( on ) {
		this.recording = !! on;
		this.root.classList.toggle( 'is-recording', this.recording );
		this.W = 0;
		this.layout();
	};

	/** Draw second t and resolve once flags are loaded and the frame is on screen. */
	Globe.prototype.renderAt = function ( t ) {
		this.seek( t );
		var waits = [];
		Array.prototype.forEach.call( this.root.querySelectorAll( 'img' ), function ( img ) {
			if ( ! img.complete ) {
				waits.push(
					new Promise( function ( res ) {
						img.addEventListener( 'load', res );
						img.addEventListener( 'error', res );
						setTimeout( res, 3000 );
					} )
				);
			}
		} );
		return Promise.all( waits ).then( function () {
			return new Promise( function ( res ) {
				requestAnimationFrame( function () {
					requestAnimationFrame( function () {
						res( true );
					} );
				} );
			} );
		} );
	};

	/** Tell the app (WKWebView message handler "trippostGlobe") what is going on. */
	Globe.prototype.emit = function ( extra ) {
		var w = window.webkit;
		var h = w && w.messageHandlers && w.messageHandlers.trippostGlobe;
		if ( ! h ) {
			return;
		}
		var m = {
			playing: this.playing,
			ended: !! ( this.M && this.S && this.S.t >= this.M.total ),
			duration: this.M ? this.M.total : 0,
			empty: ! this.M,
			sel: this.sel || null,
		};
		for ( var k in extra || {} ) {
			m[ k ] = extra[ k ];
		}
		try {
			h.postMessage( m );
		} catch ( e ) {}
	};

	Globe.prototype.toggle = function () {
		if ( ! this.M ) {
			return;
		}
		if ( this.playing ) {
			this.playing = false;
			this.setButtons( null, T.resume );
			this.showBig( true );
			this.emit();
		} else if ( this.S.t >= this.M.total ) {
			this.start();
		} else {
			this.setButtons( T.restart, T.pause );
			this.play();
		}
	};

	Globe.prototype.setButtons = function ( main, pause ) {
		if ( ! this.form ) {
			return;
		}
		if ( main ) {
			this.form.querySelector( '.tpg-primary' ).textContent = main;
		}
		this.form.querySelector( '.tpg-pause' ).textContent = pause;
	};

	Globe.prototype.showBig = function ( show ) {
		this.q( 'big' ).hidden = ! show;
	};

	/** Jump to second t (forward is cheap; backward replays from the start). */
	Globe.prototype.seek = function ( t ) {
		if ( ! this.M ) {
			return;
		}
		this.playing = false;
		this.showBig( false );
		if ( ! this.S || t < this.S.t ) {
			this.reset();
		}
		while ( this.S.t + 1e-9 < t ) {
			this.step( Math.min( FIXED, t - this.S.t ) );
		}
		this.frame();
	};

	/* ---------- start ---------- */

	function boot() {
		var nodes = document.querySelectorAll( '[data-trippost-globe]' );
		if ( ! nodes.length || ! window.d3 || ! window.topojson ) {
			return;
		}
		var globes = [];
		Array.prototype.forEach.call( nodes, function ( node ) {
			var opts = {};
			try {
				opts = JSON.parse( node.getAttribute( 'data-trippost-globe' ) ) || {};
			} catch ( e ) {}
			var g = new Globe( node, opts );
			globes.push( g );
			node.trippostGlobe = {
				seek: function ( t ) {
					g.seek( t );
				},
				play: function () {
					g.toggle();
				},
				pause: function () {
					if ( g.playing ) {
						g.toggle();
					}
				},
				resume: function () {
					if ( ! g.playing ) {
						g.toggle();
					}
				},
				restart: function () {
					g.start();
				},
				configure: function ( o ) {
					return g.configure( o );
				},
				record: function ( on ) {
					g.record( on );
				},
				renderAt: function ( t ) {
					return g.renderAt( t );
				},
				get presets() {
					return g.presets || [];
				},
				get selection() {
					return g.sel || null;
				},
				get playing() {
					return g.playing;
				},
				get duration() {
					return g.M ? g.M.total : 0;
				},
				get ready() {
					return !! g.M;
				},
			};
		} );
		window.trippostGlobe = nodes[ 0 ].trippostGlobe;
		load().then(
			function ( G ) {
				globes.forEach( function ( g ) {
					g.init( G );
					g.emit( { ready: true, presets: g.presets || [] } );
				} );
			},
			function () {
				globes.forEach( function ( g ) {
					g.q( 'empty' ).textContent = T.empty || '';
				} );
			}
		);
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
