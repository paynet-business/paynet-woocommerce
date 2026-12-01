( function () {
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	var element = window.wp && window.wp.element;
	var entities = window.wp && window.wp.htmlEntities;
	if ( ! registry || ! settings || ! element ) {
		return;
	}

	var el = element.createElement;
	var data = settings.getSetting( 'paynet_wc_data', {} );
	var decode = entities ? entities.decodeEntities : function ( s ) { return s; };
	var title = decode( data.title || 'Paynet' );
	var text = data.cardsText || {};

	function firstChoice( cards ) {
		var def = cards.filter( function ( c ) { return c.default; } )[ 0 ] || cards[ 0 ];
		return def ? String( def.id ) : 'new';
	}

	function iconsOf( list ) {
		return ( list || [] ).map( function ( i ) {
			return el( 'img', {
				key: i.id,
				className: 'paynet-wc-icon paynet-wc-icon-' + i.id + ( i.custom ? ' paynet-wc-icon-custom' : '' ),
				src: i.url,
				alt: i.label
			} );
		} );
	}

	// Saved cards (ТЗ разд. 9б); nothing when the customer has no cards. Selection is kept by Content.
	var Cards = function ( props ) {
		var cards = props.cards;
		var err = element.useState( '' );
		var error = err[ 0 ];
		var setError = err[ 1 ];

		if ( ! cards.length ) {
			return null;
		}

		function remove( card ) {
			var api = window.paynetWcCardsApi;
			if ( ! api ) {
				return;
			}
			api.confirm( card.label ).then( function ( yes ) {
				if ( ! yes ) {
					return;
				}
				api.remove( card.id ).then( function ( res ) {
					if ( ! res.ok ) {
						setError( res.message );
						return;
					}
					setError( '' );
					props.onRemoved( card );
				} );
			} );
		}

		function radio( value, label, extra, brand ) {
			return el( 'label', null,
				el( 'input', {
					type: 'radio',
					name: 'paynet_wc_card',
					value: value,
					checked: props.selected === value,
					onChange: function () { props.onSelect( value ); }
				} ),
				' ',
				brand ? el( 'img', { className: 'paynet-wc-card-brand', src: brand, alt: '' } ) : null,
				el( 'span', { className: 'paynet-wc-card-label' }, label ),
				extra ? el( 'span', { className: 'paynet-wc-card-exp' }, ' ' + extra ) : null
			);
		}

		var items = cards.map( function ( card ) {
			var exp = /99$/.test( card.expiry ) ? '' : card.expiry;
			return el( 'li', { className: 'paynet-wc-card', key: card.id },
				radio( String( card.id ), card.label, exp, card.brand ),
				el( 'button', {
					type: 'button',
					className: 'paynet-wc-card-delete',
					'data-token': card.id,
					'data-paynet-react': '1', // Handled here: the document-level handler in cards.js must skip it.
					onClick: function () { remove( card ); }
				}, text.delete || 'Delete' )
			);
		} );
		items.push( el( 'li', { className: 'paynet-wc-card paynet-wc-card-new', key: 'new' }, radio( 'new', text.newCard || 'New card', '', data.newCardIcon ) ) );

		return el( 'div', null,
			el( 'ul', { className: 'paynet-wc-cards' }, items ),
			error ? el( 'div', { className: 'paynet-wc-card-error woocommerce-error', role: 'alert' }, error ) : null
		);
	};

	// Description, the method choice (two or more methods; ТЗ этап 7б) and saved cards.
	var Content = function ( props ) {
		var methods = data.methods || [];
		var m = element.useState( methods.length ? methods[ 0 ].id : '' );
		var method = m[ 0 ];
		var setMethod = m[ 1 ];
		var c = element.useState( data.cards || [] );
		var cards = c[ 0 ];
		var setCards = c[ 1 ];
		var s = element.useState( firstChoice( data.cards || [] ) );
		var selected = s[ 0 ];
		var setSelected = s[ 1 ];

		var reg = props.eventRegistration;
		var responses = props.emitResponse;
		element.useEffect( function () {
			if ( ! reg || ! reg.onPaymentSetup ) {
				return undefined;
			}
			return reg.onPaymentSetup( function () {
				return {
					type: responses.responseTypes.SUCCESS,
					meta: { paymentMethodData: { paynet_wc_method: method, paynet_wc_card: selected } }
				};
			} );
		}, [ method, selected ] );

		function removed( card ) {
			var rest = cards.filter( function ( x ) { return x.id !== card.id; } );
			setCards( rest );
			if ( String( card.id ) === selected ) {
				setSelected( rest.length ? String( rest[ 0 ].id ) : 'new' );
			}
		}
		var cardList = el( Cards, { cards: cards, selected: selected, onSelect: setSelected, onRemoved: removed } );

		var choice = null;
		if ( methods.length ) {
			choice = el( 'ul', { className: 'paynet-wc-methods' }, methods.map( function ( item ) {
				var on = method === item.id;
				var icons = iconsOf( item.icons );
				return el( 'li', { key: item.id, className: 'paynet-wc-method paynet-wc-method-' + item.id + ( on ? ' is-selected' : '' ) },
					el( 'label', null,
						el( 'input', {
							type: 'radio',
							name: 'paynet_wc_method',
							value: item.id,
							checked: on,
							onChange: function () { setMethod( item.id ); }
						} ),
						' ',
						el( 'span', { className: 'paynet-wc-method-label' }, item.label ),
						icons.length ? el( 'span', { className: 'paynet-wc-icons' }, icons ) : null
					),
					on && 'card' === item.id ? cardList : null
				);
			} ) );
		}

		return el( 'div', null,
			data.testBadge ? el( 'p', { className: 'paynet-wc-test-badge-wrap' }, el( 'span', { className: 'paynet-wc-test-badge' }, data.testBadge ) ) : null,
			el( 'div', null, decode( data.description || '' ) ),
			choice,
			! methods.length && false !== data.cardsAlone ? cardList : null
		);
	};
	var Label = function () {
		var icons = iconsOf( data.icons );
		return el( 'span', { className: 'paynet-wc-label' },
			el( 'span', null, title ),
			icons.length ? el( 'span', { className: 'paynet-wc-icons' }, icons ) : null
		);
	};

	registry.registerPaymentMethod( {
		name: 'paynet_wc',
		label: el( Label, null ),
		content: el( Content, null ),
		edit: el( 'div', null, decode( data.description || '' ) ),
		canMakePayment: function () { return true; },
		ariaLabel: title,
		supports: { features: data.supports || [ 'products' ], showSavedCards: false, showSaveOption: false }
	} );
} )();
