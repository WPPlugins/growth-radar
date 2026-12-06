( function ( wp ) {
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var LABELS = { title: __( 'SEO title', 'growth-radar' ), description: __( 'Meta description', 'growth-radar' ), canonical: __( 'Canonical URL', 'growth-radar' ), noindex: __( 'Hide from search', 'growth-radar' ), focus_keyword: __( 'Focus keyword', 'growth-radar' ) };

	function Panel() {
		var postId = wp.data.useSelect( function ( s ) { return s( 'core/editor' ).getCurrentPostId(); }, [] );
		var state = useState( null );
		var data = state[ 0 ];
		var setData = state[ 1 ];
		var busyState = useState( false );
		var errorState = useState( '' );

		function load() {
			return wp.apiFetch( { path: '/growth-radar/v1/post/' + postId } ).then( setData, function () { setData( { connected: false, failed: true, changes: [] } ); } );
		}
		useEffect( function () { if ( postId ) { load(); } }, [ postId ] );
		// A waiting suggestion should not hide inside a closed panel.
		var hasChanges = Boolean( data && data.changes && data.changes.length );
		useEffect( function () {
			var key = 'growth-radar/growth-radar';
			var store = wp.data.select( 'core/editor' );
			if ( hasChanges && store.isEditorPanelOpened && ! store.isEditorPanelOpened( key ) ) {
				wp.data.dispatch( 'core/editor' ).toggleEditorPanelOpened( key );
			}
		}, [ hasChanges ] );

		function decide( id, action ) {
			busyState[ 1 ]( true );
			errorState[ 1 ]( '' );
			wp.apiFetch( { path: '/growth-radar/v1/decide', method: 'POST', data: { id: id, action: action } } )
				.then( load, function ( e ) { errorState[ 1 ]( e.message || __( 'That did not work. Try again.', 'growth-radar' ) ); } )
				.finally( function () { busyState[ 1 ]( false ); } );
		}

		var body;
		if ( ! data ) {
			body = el( wp.components.Spinner );
		} else if ( data.failed ) {
			body = el( 'p', null, __( 'Could not load suggestions.', 'growth-radar' ) );
		} else if ( ! data.connected ) {
			body = el( 'p', null, __( 'Connect this site from the Growth Radar menu to see suggestions here.', 'growth-radar' ) );
		} else if ( ! data.changes.length ) {
			body = el( 'p', null, __( 'No suggestions for this page right now.', 'growth-radar' ) );
		} else {
			body = data.changes.map( function ( c ) {
				var buttons = [];
				if ( data.canManage && c.status === 'proposed' ) {
					buttons.push( el( wp.components.Button, { key: 'a', variant: 'primary', disabled: busyState[ 0 ], onClick: function () { decide( c.id, 'approve' ); } }, __( 'Approve', 'growth-radar' ) ) );
					buttons.push( el( wp.components.Button, { key: 'r', variant: 'tertiary', disabled: busyState[ 0 ], onClick: function () { decide( c.id, 'reject' ); } }, __( 'Dismiss', 'growth-radar' ) ) );
				}
				if ( data.canManage && c.status === 'applied' ) {
					buttons.push( el( wp.components.Button, { key: 'u', variant: 'secondary', disabled: busyState[ 0 ], onClick: function () { decide( c.id, 'revert' ); } }, __( 'Undo', 'growth-radar' ) ) );
				}
				return el( 'div', { key: c.id, style: { marginBottom: '16px' } },
					el( 'strong', null, LABELS[ c.field ] || c.field ),
					el( 'p', { style: { margin: '4px 0' } }, String( c.value ) ),
					c.reason ? el( 'p', { className: 'description', style: { margin: '4px 0' } }, c.reason ) : null,
					el( 'div', null, buttons )
				);
			} );
		}
		return el( wp.editPost.PluginDocumentSettingPanel, { name: 'growth-radar', title: __( 'Growth Radar', 'growth-radar' ) },
			errorState[ 0 ] ? el( 'p', { role: 'alert', style: { color: '#b32d2e' } }, errorState[ 0 ] ) : null,
			body
		);
	}

	wp.plugins.registerPlugin( 'growth-radar', { render: Panel } );
} )( window.wp );
