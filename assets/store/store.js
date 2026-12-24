/**
 * ZestCart storefront behaviour (WordPress Interactivity API).
 *
 * Loaded only on pages with a ZestCart block. Everything is rendered on the
 * server first; this adds variant picking, add to cart, cart editing and
 * checkout. Plain ES module: no build step, no framework of our own.
 */
import * as wpi from '@wordpress/interactivity';

const { store, getContext, getElement } = wpi;
// WordPress 6.8+ wants handlers that call event.preventDefault() wrapped; older versions don't have it.
const withSyncEvent = wpi.withSyncEvent || ( ( fn ) => fn );

const { state } = store( 'zestcart', {
	state: {
		/**
		 * Each product's chosen options, by product ID. On a page builder the options, price
		 * and add-to-cart are separate widgets, each with its own copy of the product; they
		 * all follow this, so a choice made in one shows in the others.
		 */
		selections: {},
		get isSelected() {
			const c = getContext();
			return c.option !== undefined && ( c.selected || {} )[ c.option ] === c.value;
		},
		get isValueAvailable() {
			const c = getContext();
			if ( ! c.variants || c.option === undefined ) {
				return true;
			}
			return c.variants.some(
				( v ) =>
					v.available &&
					v.attributes[ c.option ] === c.value &&
					Object.entries( c.selected || {} ).every( ( [ name, value ] ) => name === c.option || v.attributes[ name ] === value )
			);
		},
		get selectedValue() {
			const c = getContext();
			const value = ( c.selected || {} )[ c.option ] || '';
			return ( c.labels && c.labels[ value ] ) || value;
		},
		get isActiveImage() {
			const c = getContext();
			return c.index === c.imageIndex;
		},
		get cartEmpty() {
			return ! state.cart?.items?.length;
		},
		get cartNotice() {
			return ( state.cart?.notices || [] ).join( ' ' );
		},
		// The store's order limits (minimum order amount…) aren't met yet.
		get orderLimitText() {
			return ( state.cart?.order_limits || [] ).join( ' ' );
		},
		get orderBlocked() {
			return !! state.cart?.order_limits?.length;
		},
		get placeDisabled() {
			return !! getContext().busy || state.orderBlocked;
		},
		get lineBusy() {
			const c = getContext();
			return !! c.item && c.busyKey === c.item.key;
		},
		get fieldValue() {
			const c = getContext();
			return ( c.values || {} )[ c.field ] ?? '';
		},
		get fieldError() {
			const c = getContext();
			return ( c.errors || {} )[ c.field ] || '';
		},
		get isTabSelected() {
			const c = getContext();
			return c.tab !== undefined && c.tab === c.activeTab;
		},
		get tabIndex() {
			const c = getContext();
			return c.tab !== undefined && c.tab === c.activeTab ? '0' : '-1';
		},
		get authShown() {
			return getContext().panel === state.authView;
		},
		get hasFieldError() {
			return state.fieldError !== '';
		},
		get isRateSelected() {
			const c = getContext();
			return !! c.rate && c.rate.id === state.cart?.shipping?.selected;
		},
		get hasRates() {
			return !! state.cart?.shipping?.rates?.length;
		},
		get shippingUnavailable() {
			return !! state.cart?.shipping?.unavailable;
		},
		get needsAddress() {
			return !! state.cart?.needs_shipping && ! state.cart?.shipping?.destination;
		},
		get shippingText() {
			const cart = state.cart;
			if ( ! cart?.shipping?.selected ) {
				return state.i18n.enterAddress;
			}
			return cart.totals.shipping ? cart.totals_text.shipping : state.i18n.free;
		},
		get placeLabel() {
			return state.i18n.placeOrder.replace( '%s', state.cart?.totals_text?.total || '' );
		},
		get taxNote() {
			const cart = state.cart;
			return cart?.prices_include_tax && cart.totals.tax ? state.i18n.taxIncluded.replace( '%s', cart.totals_text.tax ) : '';
		},
		get hasDiscount() {
			return !! state.cart?.totals?.discount;
		},
		get discountLabel() {
			const cart = state.cart || {};
			const names = ( cart.coupons || [] ).filter( ( c ) => c.discount ).map( ( c ) => c.code ).concat( ( cart.automatic_discounts || [] ).map( ( d ) => d.label ) );
			return names.length ? state.i18n.discountOf.replace( '%s', names.join( ', ' ) ) : state.i18n.discount;
		},
		get discountText() {
			return '−' + ( state.cart?.totals_text?.discount || '' );
		},
		get hasCoupons() {
			return !! state.cart?.coupons?.length;
		},
		get couponLabel() {
			const a = getContext().applied || {};
			if ( ! a.discount ) {
				return a.free_shipping ? state.i18n.freeDelivery : '';
			}
			return '−' + money( a.discount );
		},
		get drawerEmpty() {
			return ! state.drawerLoading && ! state.cart?.items?.length;
		},
		get freeBar() {
			return !! state.drawer?.free_bar && !! state.cart?.free_shipping && !! state.cart?.items?.length;
		},
		get freeBarText() {
			const f = state.cart?.free_shipping;
			if ( ! f ) {
				return '';
			}
			return f.remaining > 0 ? state.i18n.freeBarAway.replace( '%s', money( f.remaining ) ) : state.i18n.freeBarDone;
		},
		get freeBarWidth() {
			const f = state.cart?.free_shipping;
			return f ? `${ Math.round( 100 * ( 1 - f.remaining / Math.max( 1, f.threshold ) ) ) }%` : '0%';
		},
		get hasBump() {
			return !! state.cart?.bump;
		},
		get isMethodSelected() {
			const c = getContext();
			return c.id === c.method;
		},
	},

	actions: {
		/* Reviews */
		submitReview: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const c = getContext();
			if ( c.reviewBusy ) {
				return;
			}
			const f = new FormData( event.target );
			c.reviewBusy = true;
			c.reviewMsg = '';
			const r = yield* api( 'POST', `products/${ c.productId }/reviews`, {
				rating: Number( f.get( 'rating' ) || 0 ),
				title: String( f.get( 'title' ) || '' ),
				body: String( f.get( 'body' ) || '' ),
				name: String( f.get( 'name' ) || '' ),
				email: String( f.get( 'email' ) || '' ),
				website: String( f.get( 'website' ) || '' ),
			} );
			c.reviewBusy = false;
			const fields = r.data?.data?.fields;
			c.reviewError = ! r.ok;
			c.reviewMsg = r.ok ? r.data.message : ( fields ? Object.values( fields ).join( ' ' ) : r.data.message || state.i18n.error );
			c.reviewDone = r.ok;
		} ),

		/* Product */
		selectOption() {
			const c = getContext();
			c.selected = { ...c.selected, [ c.option ]: c.value };
			c.message = '';
			if ( c.productId ) {
				state.selections = { ...state.selections, [ c.productId ]: c.selected };
			}
		},
		showImage() {
			const c = getContext();
			const img = c.images[ c.index ];
			if ( img ) {
				c.imageIndex = c.index;
				c.imageSrc = img.src;
				c.imageSrcset = img.srcset;
			}
		},
		incQuantity() {
			const c = getContext();
			c.quantity = fitQuantity( c.quantity + ( c.qtyStep || 1 ), c.qtyMin, c.qtyStep, c.qtyMax );
		},
		decQuantity() {
			const c = getContext();
			c.quantity = fitQuantity( c.quantity - ( c.qtyStep || 1 ), c.qtyMin, c.qtyStep, c.qtyMax );
		},
		setQuantity( event ) {
			const c = getContext();
			const n = parseInt( event.target.value, 10 );
			c.quantity = fitQuantity( Number.isNaN( n ) ? c.qtyMin || 1 : n, c.qtyMin, c.qtyStep, c.qtyMax );
			event.target.value = c.quantity;
		},
		*addToCart() {
			const c = getContext();
			if ( ! c.canAdd || c.busy ) {
				return;
			}
			// Add-on fields in the product form (data-zc-item-data="name"): the product summary,
			// or, on a ZestCart Builder product page, the add-to-cart part the button sits in.
			const data = {};
			const ref = getElement().ref;
			const form = ref?.closest( '.zc-product__summary' ) || ref?.closest( '.zc-product' );
			form?.querySelectorAll( '[data-zc-item-data]' ).forEach( ( el ) => {
				if ( ( el.type === 'radio' || el.type === 'checkbox' ) && ! el.checked ) {
					return;
				}
				data[ el.dataset.zcItemData ] = el.value;
			} );
			c.busy = true;
			c.message = '';
			c.buttonText = state.i18n.adding;
			const variant = c.type === 'variable' ? findVariant( c ) : null;
			const r = yield* api( 'POST', 'cart/items', {
				product_id: c.productId,
				variant_id: variant ? variant.id : null,
				quantity: c.quantity,
				...( Object.keys( data ).length ? { data } : {} ),
			} );
			if ( r.ok ) {
				setCart( r.data );
				c.added = true;
				c.message = state.i18n.added;
				if ( state.drawer?.enabled && state.drawer?.open_on_add && document.querySelector( '.zc-drawer' ) ) {
					showDrawer();
				}
			} else {
				c.added = false;
				c.message = r.data.message || state.i18n.error;
			}
			c.busy = false;
			c.buttonText = c.canAdd ? state.i18n.addToCart : state.i18n.soldOut;
		},

		/* Cart */
		guardCheckout: withSyncEvent( ( event ) => {
			if ( state.orderBlocked ) {
				event.preventDefault();
			}
		} ),
		// Lines sold in packs step by the pack size; going below the minimum removes the line.
		*incLine() {
			const c = getContext();
			yield* updateLine( c, c.item.quantity + ( c.item.quantity_step || 1 ) );
		},
		*decLine() {
			const c = getContext();
			const q = c.item.quantity - ( c.item.quantity_step || 1 );
			yield* updateLine( c, q < ( c.item.quantity_min || 1 ) ? 0 : q );
		},
		*setLine( event ) {
			const c = getContext();
			const n = parseInt( event.target.value, 10 );
			const q = Number.isNaN( n ) || n <= 0 ? 0 : fitQuantity( n, c.item.quantity_min, c.item.quantity_step, c.item.max_quantity );
			event.target.value = q || c.item.quantity;
			yield* updateLine( c, q );
		},
		*removeLine() {
			yield* updateLine( getContext(), 0 );
		},

		/**
		 * Reloads the cart from the server, after an add-on changed it through its own route (points
		 * used, a gift card). From an add-on's store: `store( 'zestcart' ).actions.refreshCart()`.
		 * Since 0.1.10.
		 */
		*refreshCart() {
			const r = yield* api( 'GET', 'cart' );
			if ( r.ok ) {
				setCart( r.data );
			}
		},

		/* Slide-out cart */
		openDrawer: withSyncEvent( function* ( event ) {
			// No drawer (turned off) or already on the cart page: follow the link.
			if ( ! state.drawer?.enabled || state.onCartPage || event.metaKey || event.ctrlKey || event.shiftKey ) {
				return;
			}
			event.preventDefault();
			showDrawer();
			if ( ! state.cart ) {
				state.drawerLoading = true;
				const r = yield* api( 'GET', 'cart' );
				state.drawerLoading = false;
				if ( r.ok ) {
					setCart( r.data );
				}
			}
		} ),
		closeDrawer() {
			hideDrawer();
		},
		drawerKey( event ) {
			if ( ! state.drawerOpen ) {
				return;
			}
			if ( event.key === 'Escape' ) {
				hideDrawer();
				return;
			}
			// Keep Tab inside the open drawer.
			if ( event.key === 'Tab' ) {
				const panel = document.querySelector( '.zc-drawer__panel' );
				const items = [ ...panel.querySelectorAll( 'a[href], button:not([disabled]), input' ) ].filter( ( el ) => el.offsetParent !== null );
				if ( ! items.length ) {
					return;
				}
				const first = items[ 0 ];
				const last = items[ items.length - 1 ];
				if ( event.shiftKey && document.activeElement === first ) {
					event.preventDefault();
					last.focus();
				} else if ( ! event.shiftKey && document.activeElement === last ) {
					event.preventDefault();
					first.focus();
				}
			}
		},
		switchCurrency: withSyncEvent( ( event ) => {
			// The switcher is a GET form; submitting reloads the page in the new currency.
			event.target.form.requestSubmit();
		} ),
		*addBump() {
			const bump = state.cart?.bump;
			if ( ! bump ) {
				return;
			}
			const r = yield* api( 'POST', 'cart/items', { product_id: bump.product_id, quantity: 1 } );
			if ( r.ok ) {
				setCart( r.data );
			} else if ( state.cart ) {
				state.cart = { ...state.cart, notices: [ r.data.message || state.i18n.error ] };
			}
		},

		/* Coupons (cart and checkout) */
		openCoupon( event ) {
			getContext().couponOpen = true;
			const input = event.target.parentElement.querySelector( '.zc-coupon__form input' );
			setTimeout( () => input?.focus(), 0 );
		},
		typeCoupon( event ) {
			const c = getContext();
			c.couponCode = event.target.value;
			c.couponError = '';
		},
		applyCoupon: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const c = getContext();
			const code = String( c.couponCode || '' ).trim();
			if ( ! code || c.couponBusy ) {
				return;
			}
			c.couponBusy = true;
			c.couponError = '';
			const r = yield* api( 'POST', 'cart/coupons', { code } );
			c.couponBusy = false;
			if ( r.ok ) {
				setCart( r.data );
				c.couponCode = '';
				c.couponOpen = false;
			} else {
				c.couponError = r.data.message || state.i18n.error;
			}
		} ),
		*removeCoupon() {
			const c = getContext();
			const r = yield* api( 'DELETE', 'cart/coupons/' + encodeURIComponent( c.applied.code ) );
			if ( r.ok ) {
				setCart( r.data );
			}
		},

		/* Checkout */
		*toggleShipping( event ) {
			const c = getContext();
			c.shipElsewhere = event.target.checked;
			yield* refreshShipping( c );
		},
		chooseMethod( event ) {
			getContext().method = event.target.value;
		},
		/** Keeps the typed value in context (so re-renders can't wipe it) and clears that field's error. */
		*updateField( event ) {
			const c = getContext();
			const isCountry = event.type === 'change' && /\.country$/.test( c.field );
			c.values = { ...c.values, [ c.field ]: event.target.value };
			if ( c.errors && c.errors[ c.field ] ) {
				const next = { ...c.errors };
				delete next[ c.field ];
				c.errors = next;
			}
			if ( isCountry && c.isCheckout ) {
				yield* refreshShipping( c );
			}
			if ( c.field === 'email' && c.cartReminders ) {
				rememberEmailSoon( c );
			}
		},
		/** The "email me a reminder" tick box (stores that ask first). */
		consentReminders( event ) {
			const c = getContext();
			c.values = { ...c.values, cart_reminder_consent: event.target.checked };
			rememberEmailSoon( c );
		},
		/** A checkbox kept in context values (create account, keep me logged in). */
		toggleField( event ) {
			const c = getContext();
			c.values = { ...c.values, [ c.field ]: event.target.checked };
			if ( c.errors && c.errors[ c.field ] ) {
				const next = { ...c.errors };
				delete next[ c.field ];
				c.errors = next;
			}
		},

		/* Product tabs (Description, Additional information, Reviews…). */
		selectTab() {
			const c = getContext();
			c.activeTab = c.tab;
		},
		/** Arrow keys, Home and End move between tabs (the WAI-ARIA tabs pattern). */
		tabKey: withSyncEvent( ( event ) => {
			const keys = [ 'ArrowLeft', 'ArrowRight', 'Home', 'End' ];
			if ( ! keys.includes( event.key ) ) {
				return;
			}
			event.preventDefault();
			const tabs = [ ...event.target.closest( '[role="tablist"]' ).querySelectorAll( '[role="tab"]' ) ];
			const at = tabs.indexOf( event.target );
			const rtl = getComputedStyle( event.target ).direction === 'rtl';
			let next = at;
			if ( event.key === 'Home' ) {
				next = 0;
			} else if ( event.key === 'End' ) {
				next = tabs.length - 1;
			} else {
				const forward = ( event.key === 'ArrowRight' ) !== rtl;
				next = ( at + ( forward ? 1 : -1 ) + tabs.length ) % tabs.length;
			}
			tabs[ next ].focus();
			tabs[ next ].click();
		} ),
		/** Share: copy the product's address. */
		*copyLink() {
			const c = getContext();
			let ok = false;
			try {
				yield navigator.clipboard.writeText( c.url );
				ok = true;
			} catch ( e ) {
				// No clipboard API (a site without https): copy through a hidden text box.
				const box = document.createElement( 'textarea' );
				box.value = c.url;
				box.setAttribute( 'readonly', '' );
				box.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
				document.body.appendChild( box );
				box.select();
				try {
					ok = document.execCommand( 'copy' );
				} catch ( err ) {}
				box.remove();
			}
			if ( ! ok ) {
				return;
			}
			c.copied = c.done;
			yield new Promise( ( r ) => setTimeout( r, 2000 ) );
			c.copied = '';
		},

		/* Signed-out My account: log in / create account / reset password, one at a time. */
		authView: withSyncEvent( ( event ) => {
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.button > 0 ) {
				return; // Let "open in new tab" work.
			}
			event.preventDefault();
			const panel = getContext().panel;
			state.authView = panel;
			try {
				const url = new URL( window.location.href );
				url.searchParams.delete( 'reset' );
				if ( panel === 'login' ) {
					url.searchParams.delete( 'view' );
				} else {
					url.searchParams.set( 'view', panel );
				}
				window.history.replaceState( null, '', url );
			} catch ( e ) {}
			// Move focus to the first field of the view that just opened.
			window.requestAnimationFrame( () => {
				document.querySelector( '.zc-auth__panel:not([hidden]) input:not([type="checkbox"])' )?.focus();
			} );
		} ),
		togglePassword() {
			const { ref } = getElement();
			const input = ref.parentElement.querySelector( 'input' );
			const show = input.type === 'password';
			input.type = show ? 'text' : 'password';
			ref.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
			ref.setAttribute( 'aria-label', show ? state.i18n.hidePassword : state.i18n.showPassword );
			input.focus();
		},

		/* Account (log in, create account, addresses, details) */
		submitAccount: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const c = getContext();
			if ( c.busy ) {
				return;
			}
			const form = event.target;
			// "reg.email" → email (prefix dropped); "book_billing.city" → billing.city (via rename).
			const data = {};
			Object.entries( c.values || {} ).forEach( ( [ name, value ] ) => {
				let key = name;
				if ( c.prefix && key.startsWith( c.prefix + '.' ) ) {
					key = key.slice( c.prefix.length + 1 );
				}
				const dot = key.indexOf( '.' );
				if ( dot === -1 ) {
					data[ key ] = value;
					return;
				}
				const group = ( c.rename || {} )[ key.slice( 0, dot ) ] || key.slice( 0, dot );
				data[ group ] = { ...( data[ group ] || {} ), [ key.slice( dot + 1 ) ]: value };
			} );
			c.busy = true;
			c.message = '';
			c.failed = false;
			c.errors = {};
			const r = yield* api( c.method, c.endpoint, data );
			if ( r.ok && r.data.signed_in !== undefined ) {
				// Signed in or out: reload so every block (and the nonces) match the new session.
				window.location.assign( c.redirect || window.location.href.replace( /[?&]reset=sent/, '' ) );
				return;
			}
			c.busy = false;
			if ( r.ok ) {
				c.message = r.data?.notice || c.successText || '';
				if ( c.clear ) {
					const next = { ...c.values };
					c.clear.forEach( ( k ) => ( next[ k ] = '' ) );
					if ( r.data?.email_pending && c.values.email !== undefined ) {
						// The address changes once its owner confirms it from that inbox.
						next.email = r.data.email;
					}
					c.values = next;
				}
				return;
			}
			c.failed = true;
			c.message = r.data.message || state.i18n.error;
			if ( r.status === 422 && r.data.data?.fields ) {
				// Field names come back unprefixed; map them to this form's names.
				const errors = {};
				Object.entries( r.data.data.fields ).forEach( ( [ k, v ] ) => {
					let name = c.prefix ? `${ c.prefix }.${ k }` : k;
					Object.entries( c.rename || {} ).forEach( ( [ from, to ] ) => {
						if ( name.startsWith( to + '.' ) ) {
							name = from + name.slice( to.length );
						}
					} );
					errors[ name ] = v;
				} );
				c.errors = errors;
				setTimeout( () => form.querySelector( '[aria-invalid="true"]' )?.focus(), 0 );
			}
		} ),
		/** Pay for an existing order (payment link from the store). */
		payOrder: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const c = getContext();
			if ( c.busy ) {
				return;
			}
			c.busy = true;
			c.message = '';
			const r = yield* api( 'POST', `orders/${ c.key }/pay`, { payment_method: c.method } );
			if ( r.ok ) {
				window.location.assign( r.data.redirect || r.data.received_url );
				return;
			}
			c.busy = false;
			c.message = r.data.message || state.i18n.error;
		} ),
		/** My account → Subscriptions: pause, resume, cancel or keep, then show the new state. */
		subscriptionAction: withSyncEvent( function* ( event ) {
			const c = getContext();
			const btn = event.currentTarget;
			const confirmText = btn.dataset.confirm;
			// eslint-disable-next-line no-alert
			if ( confirmText && ! window.confirm( confirmText ) ) {
				return;
			}
			c.subBusy = true;
			c.subError = '';
			// A reason chosen in the cancel panel goes with the cancellation.
			const reason = btn.parentElement.querySelector( '[data-zc-reason]' )?.value || '';
			const r = yield* api( 'POST', `account/subscriptions/${ c.subId }/${ btn.dataset.action }`, 'cancel' === btn.dataset.action && reason ? { reason } : {} );
			if ( r.ok ) {
				window.location.reload();
				return;
			}
			c.subBusy = false;
			c.subError = r.data.message || state.i18n.error;
		} ),
		/** Checkout: add the checkout offer's product at its offer price, then show the updated order. */
		*addOffer() {
			const c = getContext();
			c.offerBusy = true;
			c.offerError = '';
			const r = yield* api( 'POST', 'cart/offer', { offer: c.offerId } );
			if ( r.ok ) {
				window.location.reload();
				return;
			}
			c.offerBusy = false;
			c.offerError = r.data.message || state.i18n.error;
		},
		/** My account: Cancel opens the saver's offer first. */
		openSaver() {
			getContext().saverOpen = true;
		},
		/** My account: switch a subscription to the plan chosen in the select next to the button. */
		subscriptionSwitch: withSyncEvent( function* ( event ) {
			const c = getContext();
			const btn = event.currentTarget;
			const select = btn.parentElement.querySelector( '[data-zc-switch]' );
			// eslint-disable-next-line no-alert
			if ( ! select || ( btn.dataset.confirm && ! window.confirm( btn.dataset.confirm ) ) ) {
				return;
			}
			c.subBusy = true;
			c.subError = '';
			const r = yield* api( 'POST', `account/subscriptions/${ c.subId }/switch`, { variant_id: Number( select.value ) } );
			if ( r.ok && r.data.pay_url ) {
				// An upgrade: pay the difference, then the plan changes.
				window.location.assign( r.data.pay_url );
				return;
			}
			if ( r.ok ) {
				window.location.reload();
				return;
			}
			c.subBusy = false;
			c.subError = r.data.message || state.i18n.error;
		} ),
		logout: withSyncEvent( function* ( event ) {
			// The link is WordPress's own log-out URL, used as is when JavaScript is off.
			event.preventDefault();
			const r = yield* api( 'POST', 'account/logout', {} );
			if ( r.ok ) {
				window.location.assign( window.location.pathname );
			}
		} ),
		/** Shopper left an address field: refresh delivery options and tax for the new address. */
		*addressChanged() {
			yield* refreshShipping( getContext() );
		},
		*chooseRate() {
			const c = getContext();
			const r = yield* api( 'POST', 'cart/shipping-rate', { rate_id: c.rate.id } );
			if ( r.ok ) {
				setCart( r.data );
				if ( c.errors?.shipping_rate ) {
					const next = { ...c.errors };
					delete next.shipping_rate;
					c.errors = next;
				}
			}
		},
		placeOrder: withSyncEvent( function* ( event ) {
			event.preventDefault();
			const c = getContext();
			if ( c.busy ) {
				return;
			}
			const form = event.target;
			const values = c.values || {};
			const pick = ( prefix ) => {
				const out = {};
				Object.entries( values ).forEach( ( [ name, value ] ) => {
					if ( name.startsWith( prefix + '.' ) ) {
						out[ name.slice( prefix.length + 1 ) ] = String( value ).trim();
					}
				} );
				return out;
			};

			c.busy = true;
			c.message = '';
			c.errors = {};
			const r = yield* api( 'POST', 'checkout', {
				email: String( values.email || '' ).trim(),
				billing: pick( 'billing' ),
				ship_to_billing: ! c.shipElsewhere,
				shipping: c.shipElsewhere ? pick( 'shipping' ) : {},
				payment_method: c.method || '',
				shipping_rate: state.cart?.shipping?.selected || '',
				// The total the shopper is looking at; the server refuses to charge a different one.
				expected_total: state.cart?.totals?.total,
				customer_note: values.customer_note || '',
				fields: Object.fromEntries( Object.entries( values ).filter( ( [ k ] ) => k.startsWith( 'fields.' ) ).map( ( [ k, v ] ) => [ k.slice( 7 ), v ] ) ),
				create_account: !! values.create_account,
				account_password: values.create_account ? values.account_password || '' : '',
				marketing_opt_in: !! values.marketing_opt_in,
			} );

			if ( r.ok ) {
				// Off to the payment page, or straight to the confirmation.
				window.location.assign( r.data.redirect || r.data.received_url );
				return;
			}
			c.busy = false;
			c.message = r.data.message || state.i18n.error;
			// Totals, stock or a coupon changed underneath the shopper: show the cart as it is now.
			if ( r.status === 409 ) {
				const fresh = yield* api( 'GET', 'cart' );
				if ( fresh.ok ) {
					setCart( fresh.data );
				}
			}
			if ( r.status === 422 && r.data.data?.fields ) {
				c.errors = r.data.data.fields;
				// Let the error states render, then move focus to the first problem.
				setTimeout( () => form.querySelector( '[aria-invalid="true"]' )?.focus(), 0 );
			}
		} ),
	},

	callbacks: {
		/** Opens the tab that holds the address's #target (e.g. #reviews), now and when the hash changes. */
		tabFromHash() {
			const c = getContext();
			const { ref } = getElement();
			const open = () => {
				const id = decodeURIComponent( window.location.hash.slice( 1 ) );
				const target = id && document.getElementById( id );
				const panel = target && ref.contains( target ) ? target.closest( '[role="tabpanel"]' ) : null;
				if ( panel ) {
					c.activeTab = panel.id;
					window.requestAnimationFrame( () => target.scrollIntoView( { block: 'start' } ) );
				}
			};
			open();
			window.addEventListener( 'hashchange', open );
			return () => window.removeEventListener( 'hashchange', open );
		},
		/** Recomputes price, stock and button for the current selection (mirrors Blocks::product_display()). */
		syncProduct() {
			const c = getContext();
			// Take a choice made in another part of the same product (page builders).
			const shared = c.productId ? state.selections?.[ c.productId ] : null;
			if ( shared && JSON.stringify( shared ) !== JSON.stringify( c.selected || {} ) ) {
				c.selected = { ...shared };
			}
			let { price, compare, available } = c;
			let max = c.maxQty;
			let rules = c.rules || { min: 1, max: null, step: 1 };
			let image = 0;
			if ( c.type === 'variable' ) {
				const v = findVariant( c );
				price = v ? v.price : null;
				compare = v ? v.compare : null;
				max = v ? v.maxQty : null;
				available = !! v && v.available;
				rules = v?.rules || rules;
				if ( v && v.image !== false && v.image !== null ) {
					image = v.image;
				}
			}
			// Mirrors QuantityRules::ceiling(): the lower of the maximum and the stock, in whole packs.
			let ceiling = rules.max;
			if ( max !== null && max !== undefined ) {
				ceiling = ceiling === null ? max : Math.min( ceiling, max );
			}
			ceiling = ceiling === null ? null : Math.floor( ceiling / rules.step ) * rules.step;
			if ( ceiling !== null && ceiling < rules.min ) {
				available = false;
			}
			const canAdd = available && price !== null && c.type !== 'external';
			const low = canAdd && max !== null && max <= 5;
			c.priceText = money( price );
			c.compareText = compare !== null && price !== null && compare > price ? money( compare ) : '';
			c.canAdd = canAdd;
			c.stockLow = low;
			c.qtyMax = ceiling;
			c.qtyMin = rules.min;
			c.qtyStep = rules.step;
			c.qtyNote = rules.note ?? c.qtyNote;
			c.quantity = fitQuantity( c.quantity, rules.min, rules.step, ceiling );
			if ( ! available ) {
				c.stockText = state.i18n.outOfStock;
			} else if ( low ) {
				c.stockText = state.i18n.onlyLeft.replace( '%d', max );
			} else {
				c.stockText = c.type === 'external' ? '' : state.i18n.inStock;
			}
			if ( ! c.busy ) {
				c.buttonText = canAdd ? state.i18n.addToCart : state.i18n.soldOut;
			}
			const img = c.images[ image ];
			if ( img && c.type === 'variable' ) {
				c.imageIndex = image;
				c.imageSrc = img.src;
				c.imageSrcset = img.srcset;
			}
		},
		/** Checkout opened with an email already filled in (signed-in shoppers): remember it for reminders. */
		rememberEmail() {
			const c = getContext();
			if ( c.cartReminders && c.values?.email ) {
				rememberEmailSoon( c );
			}
		},
		/** Mini cart: the count cookie is kept current by the server, even on cached pages. */
		readCount() {
			const match = document.cookie.match( /(?:^|;\s*)zestcart_items=(\d+)/ );
			state.cartCount = match ? parseInt( match[ 1 ], 10 ) : 0;
		},
	},
} );

/**
 * Saves the checkout email on the cart (for abandoned-cart reminders) shortly after typing stops.
 * Skipped until the box is ticked when the store asks for permission first.
 */
let rememberTimer = null;
let rememberedEmail = '';
function rememberEmailSoon( c ) {
	clearTimeout( rememberTimer );
	const email = String( c.values?.email || '' ).trim();
	const consent = !! c.values?.cart_reminder_consent;
	if ( ! /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test( email ) || ( c.askConsent && ! consent ) ) {
		return;
	}
	const key = `${ email }|${ consent }`;
	if ( key === rememberedEmail ) {
		return;
	}
	rememberTimer = setTimeout( () => {
		rememberedEmail = key;
		fetch( state.restUrl + 'cart/email', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-ZestCart-Nonce': state.nonce, ...( state.wpNonce ? { 'X-WP-Nonce': state.wpNonce } : {} ) },
			body: JSON.stringify( { email, consent } ),
		} ).catch( () => {
			rememberedEmail = '';
		} );
	}, 800 );
}

/**
 * The nearest allowed quantity (mirrors QuantityRules::fit()): a multiple of the pack size,
 * from the minimum up to the maximum.
 *
 * @param {number}      n    Quantity asked for.
 * @param {number}      min  Minimum (default 1).
 * @param {number}      step Pack size (default 1).
 * @param {number|null} max  Most that can be bought, or null.
 */
function fitQuantity( n, min, step, max ) {
	step = step || 1;
	min = min || 1;
	let q = Math.ceil( Math.max( n, min ) / step ) * step;
	if ( max !== null && max !== undefined && q > max ) {
		q = Math.floor( max / step ) * step;
	}
	return Math.max( q, min );
}

function findVariant( c ) {
	const selected = c.selected || {};
	return c.variants.find( ( v ) => c.options.every( ( o ) => v.attributes[ o.name ] === selected[ o.name ] ) ) || null;
}

function money( minor ) {
	if ( minor === null || minor === undefined ) {
		return '';
	}
	const value = minor / 10 ** state.decimals;
	try {
		return new Intl.NumberFormat( state.locale, { style: 'currency', currency: state.currency } ).format( value );
	} catch ( e ) {
		return value.toFixed( state.decimals );
	}
}

let drawerOpener = null;
function showDrawer() {
	drawerOpener = document.activeElement;
	state.drawerOpen = true;
	document.documentElement.classList.add( 'zc-drawer-lock' );
	setTimeout( () => document.querySelector( '.zc-drawer__close' )?.focus(), 50 );
}
function hideDrawer() {
	state.drawerOpen = false;
	document.documentElement.classList.remove( 'zc-drawer-lock' );
	drawerOpener?.focus?.();
}

function setCart( cart ) {
	cart.items.forEach( ( item ) => {
		item.unit_text = money( item.unit_price );
		item.total_text = money( item.line_total );
	} );
	cart.totals_text = Object.fromEntries( Object.entries( cart.totals ).map( ( [ k, v ] ) => [ k, money( v ) ] ) );
	if ( cart.bump ) {
		cart.bump.price_text = money( cart.bump.unit_price );
	}
	( cart.shipping?.rates || [] ).forEach( ( rate ) => {
		rate.cost_text = rate.cost ? money( rate.cost ) : state.i18n.free;
	} );
	( cart.tax_lines || [] ).forEach( ( t ) => {
		t.label = `${ t.name } (${ Number( t.rate ) }%)`;
		t.amount_text = money( t.amount );
	} );
	state.cart = cart;
	state.cartCount = cart.item_count;
}

/**
 * Sends the current delivery address so the cart can offer delivery options and work out tax.
 * Skips the request when nothing relevant changed.
 */
function* refreshShipping( c ) {
	const prefix = c.shipElsewhere ? 'shipping' : 'billing';
	const v = c.values || {};
	const destination = {
		country: v[ prefix + '.country' ] || '',
		state: v[ prefix + '.state' ] || '',
		postcode: v[ prefix + '.postcode' ] || '',
		city: v[ prefix + '.city' ] || '',
	};
	const key = JSON.stringify( destination );
	if ( ! destination.country || key === c.lastDestination ) {
		return;
	}
	c.lastDestination = key;
	const r = yield* api( 'POST', 'cart/shipping-address', destination );
	if ( r.ok ) {
		setCart( r.data );
	}
}

function* updateLine( c, quantity ) {
	if ( c.busyKey ) {
		return;
	}
	c.busyKey = c.item.key;
	const r =
		quantity <= 0
			? yield* api( 'DELETE', 'cart/items/' + c.item.key )
			: yield* api( 'PATCH', 'cart/items/' + c.item.key, { quantity } );
	c.busyKey = '';
	if ( r.ok ) {
		setCart( r.data );
	} else if ( state.cart ) {
		state.cart = { ...state.cart, notices: [ r.data.message || state.i18n.error ] };
	}
}

/**
 * Store API call. Keeps the nonce fresh; retries once if it had expired (e.g. a long-cached page).
 */
function* api( method, path, body, retry = true ) {
	const headers = { 'X-ZestCart-Nonce': state.nonce };
	if ( body ) {
		headers[ 'Content-Type' ] = 'application/json';
	}
	if ( state.wpNonce ) {
		headers[ 'X-WP-Nonce' ] = state.wpNonce;
	}
	let res;
	try {
		res = yield fetch( state.restUrl + path, {
			method,
			headers,
			credentials: 'same-origin',
			body: body ? JSON.stringify( body ) : undefined,
		} );
	} catch ( e ) {
		return { ok: false, status: 0, data: { message: state.i18n.error } };
	}
	const fresh = res.headers.get( 'X-ZestCart-Nonce' );
	if ( fresh ) {
		state.nonce = fresh;
	}
	let data = {};
	try {
		data = yield res.json();
	} catch ( e ) {}

	if ( res.status === 403 && data.code === 'zestcart_bad_nonce' && retry ) {
		try {
			const probe = yield fetch( state.restUrl + 'cart', { credentials: 'same-origin' } );
			state.nonce = probe.headers.get( 'X-ZestCart-Nonce' ) || state.nonce;
		} catch ( e ) {}
		return yield* api( method, path, body, false );
	}
	return { ok: res.ok, status: res.status, data };
}
