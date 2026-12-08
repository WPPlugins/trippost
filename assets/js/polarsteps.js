/* Trippost: Polarsteps import screen. Plain ES5, no build step. */
( function () {
	'use strict';

	var C = window.trippostPolarsteps;
	var root = document.getElementById( 'tp-ps-app' );
	if ( ! C || ! root ) {
		return;
	}
	var T = C.i18n;
	var stepsById = {};
	C.steps.forEach( function ( s ) {
		stepsById[ s.id ] = s;
	} );

	var state = {
		mode: C.mode,
		groups: C.groups,
		stepOff: {}, // step id -> true (off) / false (on), only when the user chose
		mediaOff: {},
		mediaOn: {},
		titles: {}, // mode:group id -> title
		vis: 'followers', // default for this import
		visOf: {}, // mode:group id -> 'public' | 'followers'
		open: {},
		max: C.mode === 'step' ? 0 : 30,
		maxTouched: false,
		videos: false,
		remind: true,
		cat: C.catPick ? String( C.catPick ) : '__new',
		newCat: C.newCat,
		author: String( C.me ),
		progress: C.progress,
		status: C.status,
		busy: false,
		retries: 0,
		notice: '',
		error: ''
	};

	/* ---------- helpers ---------- */

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return s.replace( /%(\d+\$)?[ds]/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	function el( tag, attrs, kids ) {
		var n = document.createElement( tag );
		attrs = attrs || {};
		Object.keys( attrs ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'text' ) {
				n.textContent = v;
			} else if ( k.indexOf( 'on' ) === 0 ) {
				n.addEventListener( k.slice( 2 ), v );
			} else if ( k === 'value' ) {
				n.value = v;
			} else if ( k === 'checked' || k === 'disabled' ) {
				n[ k ] = !! v;
			} else {
				n.setAttribute( k, v === true ? '' : v );
			}
		} );
		( kids || [] ).forEach( function ( c ) {
			if ( c === null || c === undefined || c === false ) {
				return;
			}
			n.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
		} );
		return n;
	}

	function post( action, data, ok, fail ) {
		// URL-encoded, not multipart: some hosts filter multipart requests.
		var fd = new URLSearchParams();
		fd.append( 'action', 'trippost_ps_' + action );
		fd.append( '_wpnonce', C.nonce );
		fd.append( 'token', C.token );
		Object.keys( data || {} ).forEach( function ( k ) {
			fd.append( k, data[ k ] );
		} );
		var x = new XMLHttpRequest();
		x.open( 'POST', C.ajax );
		x.onload = function () {
			var r = null;
			try {
				r = JSON.parse( x.responseText );
			} catch ( e ) {}
			if ( r && r.success ) {
				ok( r.data );
			} else {
				fail( r && r.data && r.data.message ? r.data.message : '', x.status );
			}
		};
		x.onerror = function () {
			fail( '', 0 );
		};
		x.send( fd );
	}

	function flag( cc ) {
		return cc ? el( 'img', { class: 'tp-ps-flag', src: C.flags + cc + '.svg', alt: cc.toUpperCase(), width: 20, height: 15 } ) : null;
	}

	/* ---------- selection ---------- */

	function groupMedia( g ) {
		var out = [];
		g.steps.forEach( function ( id ) {
			stepsById[ id ].media.forEach( function ( m ) {
				if ( m.t === 'p' || state.videos ) {
					out.push( m );
				}
			} );
		} );
		return out;
	}

	function sample( arr, n ) {
		if ( n < 0 || arr.length <= n ) {
			return arr.slice();
		}
		var out = [];
		for ( var i = 0; i < n; i++ ) {
			out.push( arr[ Math.floor( ( i * arr.length ) / n ) ] );
		}
		return out;
	}

	function selectedMedia( g ) {
		var all = groupMedia( g );
		var on = all.filter( function ( m ) {
			return state.mediaOn[ m.k ];
		} );
		var rest = all.filter( function ( m ) {
			return ! state.mediaOn[ m.k ] && ! state.mediaOff[ m.k ];
		} );
		var quota = state.max > 0 ? Math.max( 0, state.max - on.length ) : -1;
		var auto = {};
		sample( rest, quota ).forEach( function ( m ) {
			auto[ m.k ] = true;
		} );
		return all.filter( function ( m ) {
			return state.mediaOn[ m.k ] || auto[ m.k ];
		} );
	}

	function isChecked( g ) {
		if ( g.status === 'imported' ) {
			return false;
		}
		var def = g.status === 'new';
		for ( var i = 0; i < g.steps.length; i++ ) {
			var v = state.stepOff[ g.steps[ i ] ];
			if ( v === true ) {
				return false;
			}
			if ( v === undefined && ! def ) {
				return false;
			}
		}
		return true;
	}

	function setChecked( g, on ) {
		g.steps.forEach( function ( id ) {
			state.stepOff[ id ] = ! on;
		} );
	}

	function titleOf( g ) {
		var k = state.mode + ':' + g.id;
		return state.titles[ k ] !== undefined ? state.titles[ k ] : g.title;
	}

	function visOf( g ) {
		var k = state.mode + ':' + g.id;
		return state.visOf[ k ] || state.vis;
	}

	function words( g ) {
		return g.steps.reduce( function ( n, id ) {
			return n + stepsById[ id ].words;
		}, 0 );
	}

	/* ---------- list screen ---------- */

	function renderList() {
		var chosen = state.groups.filter( isChecked );
		var photos = chosen.reduce( function ( n, g ) {
			return n + selectedMedia( g ).length;
		}, 0 );

		var head = el( 'div', { class: 'tp-ps-head card' }, [
			el( 'h2', { text: C.trip.name } ),
			el( 'p', { text: fmt( T.tripInfo, C.trip.dates, C.steps.length, C.trip.photos, C.trip.videos ) } ),
			C.skipped.deleted || C.skipped.location ? el( 'p', { class: 'description', text: fmt( T.skipped, C.skipped.deleted, C.skipped.location ) } ) : null,
			el( 'p', {}, [ el( 'a', { href: C.startUrl, text: '← ' + T.back } ) ] )
		] );

		var catSel = el(
			'select',
			{
				onchange: function () {
					state.cat = this.value;
					render();
				}
			},
			[ el( 'option', { value: '__new', text: T.newCategory } ) ].concat(
				C.cats.map( function ( c ) {
					return el( 'option', { value: String( c.id ), text: c.name } );
				} )
			)
		);
		catSel.value = state.cat;

		var authorSel = el(
			'select',
			{
				onchange: function () {
					state.author = this.value;
				}
			},
			C.authors.map( function ( a ) {
				return el( 'option', { value: String( a.id ), text: a.name } );
			} )
		);
		authorSel.value = state.author;

		var visSel = el(
			'select',
			{
				onchange: function () {
					state.vis = this.value;
					state.visOf = {};
					render();
				}
			},
			[ el( 'option', { value: 'followers', text: T.followers } ), el( 'option', { value: 'public', text: T.everyone } ) ]
		);
		visSel.value = state.vis;

		var modeSel = el(
			'select',
			{
				onchange: function () {
					changeMode( this.value );
				}
			},
			[
				el( 'option', { value: 'step', text: T.perStep } ),
				el( 'option', { value: 'day', text: T.perDay } ),
				el( 'option', { value: 'week', text: T.perWeek } )
			]
		);
		modeSel.value = state.mode;

		var settings = el( 'div', { class: 'tp-ps-settings card' }, [
			el( 'div', { class: 'tp-ps-field' }, [ el( 'label', { text: T.groupBy } ), modeSel, el( 'span', { class: 'description', text: T.border } ) ] ),
			el( 'div', { class: 'tp-ps-field' }, [
				el( 'label', { text: T.category } ),
				catSel,
				state.cat === '__new'
					? el( 'input', {
							type: 'text',
							class: 'regular-text',
							value: state.newCat,
							oninput: function () {
								state.newCat = this.value;
							}
					  } )
					: null,
				el( 'span', { class: 'description', text: T.yearHint } )
			] ),
			el( 'div', { class: 'tp-ps-field' }, [ el( 'label', { text: T.author } ), authorSel ] ),
			el( 'div', { class: 'tp-ps-field' }, [ el( 'label', { text: T.who } ), visSel, el( 'span', { class: 'description', text: T.whoHint } ) ] ),
			el( 'div', { class: 'tp-ps-field' }, [
				el( 'label', { text: T.maxPhotos } ),
				el( 'input', {
					type: 'number',
					min: 0,
					step: 1,
					class: 'small-text',
					value: String( state.max ),
					onchange: function () {
						state.max = Math.max( 0, parseInt( this.value, 10 ) || 0 );
						state.maxTouched = true;
						render();
					}
				} ),
				el( 'span', { class: 'description', text: '0 = ' + T.all + '. ' + T.maxHint } )
			] ),
			C.trip.videos
				? el( 'div', { class: 'tp-ps-field' }, [
						el( 'label', {}, [
							el( 'input', {
								type: 'checkbox',
								checked: state.videos,
								onchange: function () {
									state.videos = this.checked;
									render();
								}
							} ),
							' ' + T.videos
						] )
				  ] )
				: null,
			C.source === 'api'
				? el( 'div', { class: 'tp-ps-field' }, [
						el( 'label', {}, [
							el( 'input', {
								type: 'checkbox',
								checked: state.remind,
								onchange: function () {
									state.remind = this.checked;
								}
							} ),
							' ' + T.remind
						] )
				  ] )
				: null
		] );

		var bar = el( 'div', { class: 'tp-ps-bar' }, [
			el( 'button', { type: 'button', class: 'button', text: T.selectAll, onclick: function () {
				state.groups.forEach( function ( g ) {
					if ( g.status !== 'imported' ) {
						setChecked( g, true );
					}
				} );
				render();
			} } ),
			el( 'button', { type: 'button', class: 'button', text: T.selectNone, onclick: function () {
				state.groups.forEach( function ( g ) {
					setChecked( g, false );
				} );
				render();
			} } ),
			el( 'button', { type: 'button', class: 'button', text: T.selectNew, onclick: function () {
				state.groups.forEach( function ( g ) {
					setChecked( g, g.status === 'new' );
				} );
				render();
			} } ),
			el( 'span', { class: 'tp-ps-count', text: fmt( T.summary, chosen.length, state.groups.length, photos ) } )
		] );

		var rows = [];
		state.groups.forEach( function ( g ) {
			rows.push( row( g ) );
			if ( state.open[ g.id ] ) {
				rows.push( detail( g ) );
			}
		} );

		var table = el( 'table', { class: 'widefat tp-ps-list' }, [
			el( 'thead', {}, [
				el( 'tr', {}, [
					el( 'td', { class: 'check-column' } ),
					el( 'th', { class: 'tp-ps-th-thumb' } ),
					el( 'th', { text: T.colPost } ),
					el( 'th', { text: T.colDate } ),
					el( 'th', { text: T.colPlace } ),
					el( 'th', { text: T.colPhotos } ),
					el( 'th', { text: T.colWords } ),
					el( 'th', { text: T.colWho } ),
					el( 'th', { text: T.colStatus } )
				] )
			] ),
			el( 'tbody', {}, rows )
		] );

		var go = el( 'p', { class: 'tp-ps-go' }, [
			el( 'button', {
				type: 'button',
				class: 'button button-primary button-hero',
				disabled: ! chosen.length || state.busy,
				text: state.busy ? T.importing : fmt( T.import, chosen.length ),
				onclick: startImport
			} )
		] );

		return [ head, settings, bar, table, go ];
	}

	function row( g ) {
		var sel = selectedMedia( g );
		var all = groupMedia( g );
		var thumbSrc = ( sel[ 0 ] || all[ 0 ] || {} ).th;
		var first = stepsById[ g.steps[ 0 ] ];
		var status = { new: T.stNew, exists: T.stExists, imported: T.stImported }[ g.status ];
		var checked = isChecked( g );

		return el(
			'tr',
			{
				class: 'tp-ps-row' + ( checked ? ' is-on' : '' ) + ( state.open[ g.id ] ? ' is-open' : '' ),
				onclick: function ( e ) {
					if ( /INPUT|A|BUTTON|SELECT|OPTION/.test( e.target.tagName ) ) {
						return;
					}
					state.open[ g.id ] = ! state.open[ g.id ];
					render();
				}
			},
			[
				el( 'th', { class: 'check-column' }, [
					el( 'input', {
						type: 'checkbox',
						checked: checked,
						disabled: g.status === 'imported',
						onchange: function () {
							setChecked( g, this.checked );
							render();
						}
					} )
				] ),
				el( 'td', { class: 'tp-ps-thumb' }, [ thumbSrc ? el( 'img', { src: thumbSrc, alt: '', loading: 'lazy' } ) : el( 'span', { class: 'tp-ps-nothumb' } ) ] ),
				el( 'td', {}, [
					el( 'input', {
						type: 'text',
						class: 'tp-ps-title',
						value: titleOf( g ),
						oninput: function () {
							state.titles[ state.mode + ':' + g.id ] = this.value;
						}
					} ),
					g.steps.length > 1 ? el( 'div', { class: 'description', text: fmt( T.steps, g.steps.length ) } ) : null
				] ),
				el( 'td', { text: g.date } ),
				el( 'td', {}, [ flag( g.country ), ' ', first.place ] ),
				el( 'td', { text: all.length === sel.length ? String( all.length ) : fmt( T.photosOf, sel.length, all.length ) } ),
				el( 'td', { text: String( words( g ) ) } ),
				el( 'td', {}, [ whoSel( g ) ] ),
				el( 'td', {}, [
					el( 'span', { class: 'tp-ps-status tp-ps-' + g.status, text: status } ),
					g.post ? el( 'div', {}, [ el( 'a', { href: g.post.edit || g.post.view, target: '_blank', text: g.post.title || '#' + g.post.id } ) ] ) : null
				] )
			]
		);
	}

	function whoSel( g ) {
		var sel = el(
			'select',
			{
				class: 'tp-ps-who',
				disabled: g.status === 'imported',
				onchange: function () {
					state.visOf[ state.mode + ':' + g.id ] = this.value;
				}
			},
			[ el( 'option', { value: 'followers', text: T.followers } ), el( 'option', { value: 'public', text: T.everyone } ) ]
		);
		sel.value = visOf( g );
		return sel;
	}

	function detail( g ) {
		var sel = {};
		selectedMedia( g ).forEach( function ( m ) {
			sel[ m.k ] = true;
		} );
		var parts = [];
		g.steps.forEach( function ( id ) {
			var s = stepsById[ id ];
			parts.push( el( 'h4', {}, [ flag( s.country ), ' ' + s.title + ' · ' + s.date ] ) );
			parts.push( el( 'div', { class: 'tp-ps-text', text: s.text || T.noText } ) );
			var grid = s.media
				.filter( function ( m ) {
					return m.t === 'p' || state.videos;
				} )
				.map( function ( m ) {
					return el( 'label', { class: 'tp-ps-photo' + ( sel[ m.k ] ? ' is-on' : '' ) + ( m.t === 'v' ? ' is-video' : '' ), title: m.t === 'v' ? T.video : null }, [
						m.th ? el( 'img', { src: m.th, alt: '', loading: 'lazy' } ) : el( 'span', { class: 'tp-ps-nothumb', text: m.t === 'v' ? T.video : '' } ),
						m.t === 'v' ? el( 'span', { class: 'tp-ps-play', text: '▶' } ) : null,
						el( 'input', {
							type: 'checkbox',
							checked: !! sel[ m.k ],
							onchange: function () {
								if ( this.checked ) {
									state.mediaOn[ m.k ] = true;
									delete state.mediaOff[ m.k ];
								} else {
									state.mediaOff[ m.k ] = true;
									delete state.mediaOn[ m.k ];
								}
								render();
							}
						} )
					] );
				} );
			if ( grid.length ) {
				parts.push( el( 'div', { class: 'tp-ps-grid' }, grid ) );
			}
		} );
		return el( 'tr', { class: 'tp-ps-detail' }, [ el( 'td', { colspan: 9 }, parts ) ] );
	}

	function changeMode( mode ) {
		state.busy = true;
		post(
			'groups',
			{ mode: mode },
			function ( groups ) {
				state.mode = mode;
				state.groups = groups;
				state.open = {};
				if ( ! state.maxTouched ) {
					state.max = mode === 'step' ? 0 : 30;
				}
				state.busy = false;
				render();
			},
			function ( msg ) {
				state.busy = false;
				state.error = msg || T.error;
				render();
			}
		);
	}

	/* ---------- import ---------- */

	function startImport() {
		var posts = state.groups.filter( isChecked ).map( function ( g ) {
			return {
				steps: g.steps,
				title: titleOf( g ),
				vis: visOf( g ),
				media: selectedMedia( g ).map( function ( m ) {
					return m.k;
				} )
			};
		} );
		state.busy = true;
		state.error = '';
		render();
		post(
			'plan',
			{
				posts: JSON.stringify( posts ),
				category: state.cat === '__new' ? 0 : state.cat,
				new_category: state.cat === '__new' ? state.newCat : '',
				author: state.author,
				remind: state.remind && C.source === 'api' ? 1 : ''
			},
			function ( progress ) {
				state.progress = progress;
				state.status = 'running';
				render();
				run();
			},
			function ( msg ) {
				state.busy = false;
				state.error = msg || T.error;
				render();
			}
		);
	}

	function run() {
		state.busy = true;
		post(
			'run',
			{},
			function ( progress ) {
				state.retries = 0;
				state.notice = '';
				state.progress = progress;
				if ( progress.done ) {
					state.status = 'done';
					state.busy = false;
					render();
					return;
				}
				render();
				setTimeout( run, 300 );
			},
			function ( msg, code ) {
				if ( code === 403 || code === 404 || msg ) {
					state.busy = false;
					state.error = msg || T.error;
					render();
					return;
				}
				state.retries++;
				if ( state.retries <= 5 ) {
					state.notice = T.retrying;
					render();
					setTimeout( run, 5000 );
				} else {
					state.busy = false;
					state.notice = '';
					state.error = T.stopped;
					render();
				}
			}
		);
	}

	function renderProgress() {
		var p = state.progress;
		var out = [];
		if ( ! p.done ) {
			var total = p.posts_total + p.media_total;
			var pct = total ? Math.round( ( 100 * ( p.posts_done + p.media_done ) ) / total ) : 0;
			out.push(
				el( 'div', { class: 'card tp-ps-progress' }, [
					el( 'h2', { text: C.trip.name } ),
					el( 'div', { class: 'tp-ps-meter' }, [ el( 'span', { style: 'width:' + pct + '%' } ) ] ),
					el( 'p', { text: fmt( T.progress, p.posts_done, p.posts_total, p.media_done, p.media_total ) } ),
					p.current ? el( 'p', { class: 'description', text: fmt( T.now, p.current ) } ) : null,
					el( 'p', { class: 'description', text: T.keepOpen } ),
					state.busy ? null : el( 'p', {}, [ el( 'button', { type: 'button', class: 'button button-primary', text: T.continue, onclick: function () {
						state.error = '';
						state.retries = 0;
						run();
					} } ) ] )
				] )
			);
		} else {
			out.push(
				el( 'div', { class: 'card tp-ps-done' }, [
					el( 'h2', { text: fmt( T.done, p.list.length ) } ),
					el( 'p', { text: T.doneHint } ),
					C.source === 'api' ? el( 'p', { class: 'tp-ps-private', text: T.privateAgain } ) : null,
					p.small ? el( 'p', { class: 'description', text: fmt( T.small, p.small ) } ) : null,
					el( 'p', {}, [
						el( 'a', { class: 'button button-primary', href: C.drafts, text: T.openDrafts } ),
						' ',
						el( 'button', { type: 'button', class: 'button', text: T.undo, onclick: undo } ),
						' ',
						el( 'button', { type: 'button', class: 'button-link', text: T.cleanup, title: T.cleanupHint, onclick: cleanup } )
					] )
				] )
			);
			out.push(
				el(
					'table',
					{ class: 'widefat striped tp-ps-result' },
					[
						el(
							'tbody',
							{},
							p.list.map( function ( r ) {
								return el( 'tr', {}, [
									el( 'td', {}, [ el( 'a', { href: r.edit, text: r.title } ) ] ),
									el( 'td', { text: String( r.photos ) + ( r.failed ? ' (+' + r.failed + ' ✕)' : '' ) } )
								] );
							} )
						)
					]
				)
			);
		}
		if ( p.errors && p.errors.length ) {
			out.push(
				el( 'div', { class: 'notice notice-warning inline' }, [
					el( 'p', {}, [ el( 'strong', { text: T.errors } ) ] ),
					el(
						'ul',
						{},
						p.errors.map( function ( e ) {
							return el( 'li', { text: e } );
						} )
					)
				] )
			);
		}
		return out;
	}

	function undo() {
		if ( ! window.confirm( T.undoConfirm ) ) {
			return;
		}
		post(
			'undo',
			{},
			function ( r ) {
				state.notice = fmt( T.undone, r.trashed, r.media, r.kept );
				state.progress = null;
				state.status = 'undone';
				changeMode( state.mode );
			},
			function ( msg ) {
				state.error = msg || T.error;
				render();
			}
		);
	}

	function cleanup() {
		if ( ! window.confirm( T.cleanupHint ) ) {
			return;
		}
		post(
			'cleanup',
			{},
			function ( r ) {
				window.location.href = r.url;
			},
			function ( msg ) {
				state.error = msg || T.error;
				render();
			}
		);
	}

	/* ---------- render ---------- */

	function render() {
		var y = window.scrollY;
		root.innerHTML = '';
		if ( state.error ) {
			root.appendChild( el( 'div', { class: 'notice notice-error inline' }, [ el( 'p', { text: state.error } ) ] ) );
		}
		if ( state.notice ) {
			root.appendChild( el( 'div', { class: 'notice notice-info inline' }, [ el( 'p', { text: state.notice } ) ] ) );
		}
		var parts = state.progress && ( state.status === 'running' || state.status === 'done' ) ? renderProgress() : renderList();
		parts.forEach( function ( p ) {
			if ( p ) {
				root.appendChild( p );
			}
		} );
		window.scrollTo( 0, y );
	}

	render();
	// Opened again while an import was busy: carry on.
	if ( state.status === 'running' && state.progress && ! state.progress.done ) {
		run();
	}
} )();
