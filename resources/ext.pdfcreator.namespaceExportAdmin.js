'use strict';

( function () {
	const $container = $( '.pdfcreator-namespace-exports' );
	if ( !$container.length ) {
		return;
	}
	$( '#oojsplus-skeleton-cnt' ).empty();

	const sourcesUrl = mw.util.wikiScript( 'rest' ) + '/pdfcreator/export-sources';
	const terminalStates = [ 'completed', 'partially-completed', 'failed', 'cancelled' ];
	const sourceApis = new Map();
	let exportSources = [];
	let availableSources = [];

	function getSourceApi( source ) {
		if ( !sourceApis.has( source.wikiId ) ) {
			sourceApis.set( source.wikiId, new mw.Api( { ajax: { url: source.apiUrl } } ) );
		}
		return sourceApis.get( source.wikiId );
	}

	function normalizeSource( source ) {
		const restUrl = new URL( source.restUrl, window.location.href );
		const apiUrl = new URL( source.apiUrl, window.location.href );
		if ( restUrl.origin !== window.location.origin ||
			apiUrl.origin !== window.location.origin
		) {
			throw new Error( mw.msg(
				'pdfcreator-namespace-export-source-origin-error'
			) );
		}
		return Object.assign( {}, source, {
			restUrl: restUrl.href.replace( /\/+$/, '' ),
			apiUrl: apiUrl.href
		} );
	}

	async function readResponse( response ) {
		const text = await response.text();
		let result = null;
		if ( text ) {
			try {
				result = JSON.parse( text );
			} catch ( error ) {
				result = null;
			}
		}
		if ( !response.ok ) {
			const message = result && ( result.message || result.detail ||
				( result.error && ( result.error.message || result.error.info ||
					result.error ) ) );
			throw new Error(
				typeof message === 'string' ? message :
					mw.msg( 'pdfcreator-namespace-export-request-error' )
			);
		}
		return result;
	}

	async function request( source, path, method, data ) {
		const options = {
			method: method || 'GET',
			credentials: 'same-origin',
			cache: 'no-store',
			headers: { Accept: 'application/json' }
		};
		if ( data ) {
			options.headers[ 'Content-Type' ] = 'application/json';
			options.body = JSON.stringify(
				Object.assign( {}, data,
					{ token: await getSourceApi( source ).getToken( 'csrf' ) } )
			);
		}
		const response = await fetch(
			source.restUrl + '/pdfcreator/exports' + path, options
		);
		return readResponse( response );
	}

	function restLink( source, path ) {
		return source.restUrl + '/pdfcreator/exports' + path;
	}

	async function loadNamespaceOptions( source ) {
		const result = await getSourceApi( source ).get( {
			action: 'query',
			meta: 'siteinfo',
			siprop: 'namespaces',
			formatversion: 2
		} );
		return Object.values( result.query.namespaces )
			.filter( ( namespace ) => namespace.content )
			.map( ( namespace ) => ( {
				data: Number( namespace.id ),
				label: namespace.name || namespace[ '*' ] ||
					mw.msg( 'blanknamespace' )
			} ) );
	}

	function NamespaceExportDialog( config ) {
		NamespaceExportDialog.super.call( this, config );
		this.sources = config.sources;
		this.namespaceOptions = [];
		this.loadNamespaceOptions = config.loadNamespaceOptions;
		this.onStart = config.onStart;
	}
	OO.inheritClass( NamespaceExportDialog, OO.ui.ProcessDialog );

	NamespaceExportDialog.static.name = 'NamespaceExportDialog';
	NamespaceExportDialog.static.title = mw.msg( 'pdfcreator-namespace-export-dialog-title' );
	NamespaceExportDialog.static.size = 'medium';
	NamespaceExportDialog.static.actions = [
		{
			action: 'start',
			label: mw.msg( 'pdfcreator-namespace-export-dialog-start' ),
			flags: [ 'primary', 'progressive' ]
		},
		{
			action: 'cancel',
			label: mw.msg( 'cancel' ),
			flags: [ 'safe' ]
		}
	];

	NamespaceExportDialog.prototype.initialize = function () {
		NamespaceExportDialog.parent.prototype.initialize.call( this );
		this.panel = new OO.ui.PanelLayout( {
			padded: true,
			expanded: false
		} );
		this.allNamespacesInput = new OO.ui.CheckboxInputWidget();
		this.namespaceInput = new OO.ui.CheckboxMultiselectInputWidget( {
			options: [],
			value: []
		} );
		if ( this.sources.length > 1 ) {
			this.sourceInput = new OO.ui.DropdownInputWidget( {
				options: this.sources.map( ( source ) => ( {
					data: source.wikiId,
					label: source.label
				} ) ),
				value: this.sources[ 0 ].wikiId
			} );
			this.sourceInput.connect( this, {
				change: 'loadSelectedSourceNamespaces'
			} );
			this.panel.$element.append( new OO.ui.FieldLayout(
				this.sourceInput, {
					label: mw.msg(
						'pdfcreator-namespace-export-dialog-wiki'
					),
					align: 'top'
				}
			).$element );
		}
		this.namespaceInput.connect( this, {
			change: 'updateStartAbility'
		} );
		this.allNamespacesInput.connect( this, {
			change: 'updateStartAbility'
		} );
		this.panel.$element.append(
			new OO.ui.FieldLayout( this.allNamespacesInput, {
				label: mw.msg(
					'pdfcreator-namespace-export-dialog-all-namespaces'
				),
				align: 'inline'
			} ).$element,
			new OO.ui.FieldLayout( this.namespaceInput, {
				label: mw.msg(
					'pdfcreator-namespace-export-dialog-namespaces'
				),
				align: 'top'
			} ).$element
		);
		this.$body.append( this.panel.$element );
		this.namespaceLoading = false;
		this.allNamespacesInput.setDisabled( true );
		this.namespaceInput.setDisabled( true );
		this.updateStartAbility();
	};

	NamespaceExportDialog.prototype.getSetupProcess = function ( data ) {
		return NamespaceExportDialog.parent.prototype.getSetupProcess
			.call( this, data ).next( () => {
				this.namespaceInput.setValue( [] );
				this.allNamespacesInput.setSelected( false );
				return this.loadSelectedSourceNamespaces();
			} );
	};

	NamespaceExportDialog.prototype.loadSelectedSourceNamespaces =
		function () {
			const source = this.getSelectedSource();
			this.namespaceRequest = ( this.namespaceRequest || 0 ) + 1;
			const requestId = this.namespaceRequest;
			this.namespaceLoading = true;
			this.namespaceInput.setDisabled( true );
			this.allNamespacesInput.setDisabled( true );
			this.updateStartAbility();
			return this.loadNamespaceOptions( source ).then( ( options ) => {
				if ( requestId !== this.namespaceRequest ) {
					return;
				}
				this.namespaceOptions = options;
				this.namespaceInput.setOptions( options );
				this.namespaceInput.setValue( [] );
				this.namespaceInput.setDisabled( false );
				this.allNamespacesInput.setDisabled(
					options.length === 0
				);
			} ).catch( ( error ) => {
				if ( requestId !== this.namespaceRequest ) {
					return;
				}
				this.namespaceOptions = [];
				this.namespaceInput.setOptions( [] );
				showError( error );
			} ).finally( () => {
				if ( requestId !== this.namespaceRequest ) {
					return;
				}
				this.namespaceLoading = false;
				this.updateStartAbility();
			} );
		};

	NamespaceExportDialog.prototype.getSelectedSource = function () {
		if ( !this.sourceInput ) {
			return this.sources[ 0 ];
		}
		return this.sources.find(
			( source ) => source.wikiId === this.sourceInput.getValue()
		) || this.sources[ 0 ];
	};

	NamespaceExportDialog.prototype.getSelectedNamespaces = function () {
		if ( this.allNamespacesInput.isSelected() ) {
			return this.namespaceOptions.map( ( option ) => option.data );
		}
		return this.namespaceInput.getValue().map( Number );
	};

	NamespaceExportDialog.prototype.updateStartAbility = function () {
		const allSelected = this.allNamespacesInput.isSelected();
		this.namespaceInput.setDisabled(
			this.namespaceLoading || allSelected ||
				this.namespaceOptions.length === 0
		);
		this.actions.setAbilities( {
			start: !this.namespaceLoading &&
				( ( allSelected && this.namespaceOptions.length > 0 ) ||
					this.namespaceInput.getValue().length > 0 )
		} );
	};

	NamespaceExportDialog.prototype.getActionProcess = function ( action ) {
		return NamespaceExportDialog.parent.prototype.getActionProcess
			.call( this, action ).next( () => {
				if ( action !== 'start' ) {
					this.close();
					return;
				}
				const deferred = $.Deferred();
				this.pushPending();
				this.onStart(
					this.getSelectedSource(),
					this.getSelectedNamespaces()
				).then( () => {
					this.popPending();
					this.close( { reload: true } );
					deferred.resolve();
				} ).catch( ( error ) => {
					this.popPending();
					deferred.reject( new OO.ui.Error(
						error.message
					) );
				} );
				return deferred.promise();
			} );
	};

	NamespaceExportDialog.prototype.getBodyHeight = function () {
		return this.$body[ 0 ].scrollHeight;
	};

	const $toolbar = $( '<div>' ).addClass(
		'pdfcreator-namespace-exports-toolbar'
	);
	const $toolbarActions = $( '<div>' ).addClass(
		'pdfcreator-namespace-exports-toolbar-actions'
	);
	const $toolbarFilters = $( '<div>' ).addClass(
		'pdfcreator-namespace-exports-toolbar-filters'
	);
	const $feedback = $( '<div>' )
		.addClass( 'pdfcreator-namespace-exports-feedback' )
		.attr( { role: 'status', 'aria-live': 'polite' } );
	const $table = $( '<table>' )
		.addClass( 'pdfcreator-namespace-exports-table' );
	const $caption = $( '<caption>' )
		.addClass( 'pdfcreator-namespace-exports-caption' )
		.text( mw.msg( 'pdfcreator-namespace-export-table-caption' ) );
	const $thead = $( '<thead>' ).append( $( '<tr>' ).append(
		$( '<th>' ).attr( 'scope', 'col' )
			.text( mw.msg(
				'pdfcreator-namespace-export-column-select'
			) ),
		$( '<th>' ).attr( 'scope', 'col' )
			.addClass( 'pdfcreator-namespace-exports-source-column' )
			.text( mw.msg(
				'pdfcreator-namespace-export-column-source'
			) ),
		$( '<th>' ).attr( 'scope', 'col' )
			.text( mw.msg( 'pdfcreator-namespace-export-column-name' ) ),
		$( '<th>' ).attr( 'scope', 'col' )
			.text( mw.msg(
				'pdfcreator-namespace-export-column-created'
			) ),
		$( '<th>' ).attr( 'scope', 'col' )
			.text( mw.msg(
				'pdfcreator-namespace-export-column-actions'
			) )
	) );
	const $tbody = $( '<tbody>' );
	$table.append( $caption, $thead, $tbody );
	const $tableWrap = $( '<div>' )
		.addClass( 'pdfcreator-namespace-exports-table-wrap' )
		.append( $table );
	const rowStore = new OOJSPlus.ui.data.store.Store( {
		data: [],
		autoLoad: false,
		pageSize: Number.MAX_SAFE_INTEGER,
		remoteFilter: false,
		remoteSort: false,
		sorter: { created: { direction: 'DESC' } }
	} );
	const filterFactory = new OOJSPlus.ui.data.FilterFactory();
	const externalFilter = new OOJSPlus.ui.data.grid.ExternalFilter( {
		store: rowStore,
		sortOptions: {
			sourceName: mw.msg( 'pdfcreator-namespace-export-column-source' ),
			namespaceName: mw.msg(
				'pdfcreator-namespace-export-column-name'
			),
			created: mw.msg( 'pdfcreator-namespace-export-column-created' )
		},
		filterOptions: {
			sourceName: {
				key: 'sourceName',
				label: mw.msg(
					'pdfcreator-namespace-export-column-source'
				),
				filter: filterFactory.makeFilter( {
					type: 'string',
					filterName: mw.msg(
						'pdfcreator-namespace-export-column-source'
					)
				} )
			},
			namespaceName: {
				key: 'namespaceName',
				label: mw.msg(
					'pdfcreator-namespace-export-filter-name-label'
				),
				filter: filterFactory.makeFilter( {
					type: 'string',
					filterName: mw.msg(
						'pdfcreator-namespace-export-filter-name-label'
					)
				} )
			},
			createdDate: {
				key: 'createdDate',
				label: mw.msg(
					'pdfcreator-namespace-export-filter-created-date'
				),
				filter: filterFactory.makeFilter( {
					type: 'date',
					filterName: mw.msg(
						'pdfcreator-namespace-export-filter-created-date'
					)
				} )
			}
		}
	} );
	const $newButton = new OO.ui.ButtonWidget( {
		label: mw.msg( 'pdfcreator-namespace-export-toolbar-new' ),
		icon: 'add',
		disabled: true,
		flags: [ 'primary', 'progressive' ]
	} );
	const $selectAllButton = new OO.ui.ButtonWidget( {
		label: mw.msg( 'pdfcreator-namespace-export-toolbar-select-all' )
	} );
	const $deleteSelectedButton = new OO.ui.ButtonWidget( {
		label: mw.msg( 'pdfcreator-namespace-export-toolbar-delete-selected', 0 ),
		icon: 'trash',
		flags: [ 'destructive' ],
		disabled: true
	} );
	$toolbarActions.append(
		$newButton.$element,
		$deleteSelectedButton.$element,
		$selectAllButton.$element
	);
	$toolbarFilters.append( externalFilter.$element );
	$toolbar.append( $toolbarActions, $toolbarFilters );
	$container.append( $toolbar, $feedback, $tableWrap );
	const selectedRows = new Set();
	let allRows = [];
	let visibleRows = [];
	let bulkDeleting = false;

	function showError( error ) {
		$feedback.text( error.message || mw.msg( 'pdfcreator-namespace-export-request-error' ) )
			.addClass( 'pdfcreator-namespace-exports-feedback-error' );
	}

	function makeActionButton( label, icon, onClick, href ) {
		const config = {
			label: label,
			icon: icon,
			framed: true,
			invisibleLabel: true
		};
		if ( href ) {
			config.href = href;
		}
		const button = new OO.ui.ButtonWidget( config );
		button.$element.find( '.oo-ui-buttonElement-button' ).attr( {
			'aria-label': label,
			title: label
		} );
		if ( onClick ) {
			button.on( 'click', onClick );
		}
		return button.$element;
	}

	function getRowKey( record, namespace, source ) {
		const namespaceId = Number( namespace.namespaceId );
		return Number.isInteger( namespaceId ) ?
			source.wikiId + ':' + record.exportId + ':' +
				namespaceId :
			null;
	}

	function getRowState( record, namespace ) {
		return namespace.state || record.state;
	}

	function makeStoreRow( record, namespace, source ) {
		const createdTimestamp = record.createdAt ? new Date( record.createdAt ).getTime() : 0;
		const createdDate = createdTimestamp ? Number(
			new Date( createdTimestamp ).toISOString().slice( 0, 10 ).replace( /-/g, '' )
		) : 0;
		return {
			record: record,
			namespace: namespace,
			rowKey: getRowKey( record, namespace, source ),
			sourceName: source.label,
			namespaceName: namespace.namespaceName || mw.msg( 'blanknamespace' ),
			created: createdTimestamp,
			createdDate: createdDate,
			source: source
		};
	}

	function canDeleteRow( record, namespace, source ) {
		return getRowKey( record, namespace, source ) !== null &&
			namespace.state !== 'deleted' &&
			terminalStates.includes( getRowState( record, namespace ) );
	}

	function updateBulkButtons() {
		const selectedCount = allRows.filter( ( row ) => {
			const key = getRowKey( row.record, row.namespace, row.source );
			return key !== null && selectedRows.has( key ) &&
				canDeleteRow( row.record, row.namespace, row.source );
		} ).length;
		const visibleDeletableRows = visibleRows.filter(
			( row ) => canDeleteRow( row.record, row.namespace, row.source )
		);
		const allVisibleSelected = visibleDeletableRows.length > 0 &&
			visibleDeletableRows.every(
				( row ) => selectedRows.has( getRowKey(
					row.record, row.namespace, row.source
				) )
			);
		$deleteSelectedButton.setLabel( mw.msg(
			'pdfcreator-namespace-export-toolbar-delete-selected',
			selectedCount
		) );
		$deleteSelectedButton.setDisabled( selectedCount === 0 || bulkDeleting );
		$selectAllButton.setLabel( mw.msg(
			allVisibleSelected ?
				'pdfcreator-namespace-export-toolbar-clear-selection' :
				'pdfcreator-namespace-export-toolbar-select-all'
		) );
		$selectAllButton.setDisabled(
			visibleDeletableRows.length === 0 || bulkDeleting
		);
	}

	function renderRecord( record, namespace, source ) {
		const $row = $( '<tr>' );
		const $select = $( '<td>' );
		const $source = $( '<td>' )
			.addClass( 'pdfcreator-namespace-exports-source-column' )
			.text( source.label );
		const $name = $( '<td>' );
		const namespaceName = namespace.namespaceName ||
			mw.msg( 'blanknamespace' );
		const $nameLabel = $( '<div>' )
			.addClass( 'pdfcreator-namespace-exports-name' )
			.text( namespaceName );
		const namespaceState = namespace.state || record.state;
		const state = record.state === 'cancelling' ? record.state :
			namespaceState;
		const stateKey = 'pdfcreator-namespace-export-state-' + state;
		const stateLabel = mw.message( stateKey ).exists() ?
			mw.msg( stateKey ) : state;
		// eslint-disable-next-line mediawiki/class-doc
		$row.addClass( 'pdfcreator-namespace-exports-row-' + state );
		const progress = mw.msg(
			'pdfcreator-namespace-export-progress',
			namespace.completedDocuments || 0, namespace.totalDocuments || 0
		);
		const $status = $( '<div>' )
			.addClass( 'pdfcreator-namespace-exports-status' ).append(
				$( '<span>' )
					.addClass( 'pdfcreator-namespace-exports-state' )
					.text( stateLabel ),
				document.createTextNode( ' - ' + progress )
			);
		$name.append( $nameLabel, $status );
		if ( namespace.message ) {
			$name.append( $( '<div>' )
				.addClass( 'pdfcreator-namespace-exports-status' )
				.text( namespace.message ) );
		}

		const created = record.createdAt ? new Date( record.createdAt ) : null;
		const createdText = created && !Number.isNaN( created.getTime() ) ? created.toLocaleString() : '';
		const $created = $( '<td>' ).text( createdText );
		const $actions = $( '<td>' ).addClass( 'pdfcreator-namespace-exports-actions' );
		const namespaceId = Number( namespace.namespaceId );
		const hasNamespaceId = Number.isInteger( namespaceId );
		const namespaceTerminal = terminalStates.includes( namespaceState );
		const rowKey = getRowKey( record, namespace, source );
		const checkbox = new OO.ui.CheckboxInputWidget( {
			selected: rowKey !== null && selectedRows.has( rowKey ),
			disabled: !canDeleteRow( record, namespace, source ),
			'aria-label': mw.msg( 'pdfcreator-namespace-export-select-row', namespaceName, source.label )
		} );

		checkbox.on( 'change', ( selected ) => {
			if ( !rowKey ) {
				return;
			}
			if ( selected ) {
				selectedRows.add( rowKey );
			} else {
				selectedRows.delete( rowKey );
			}
			updateBulkButtons();
		} );
		$select.append( checkbox.$element );

		if ( hasNamespaceId && !namespaceTerminal &&
			namespace.state !== 'cancelling' &&
			record.state !== 'cancelling'
		) {
			$actions.append( makeActionButton(
				mw.msg(
					'pdfcreator-namespace-export-cancel-aria',
					namespaceName
				), 'close', async () => {
					if ( await OO.ui.confirm( mw.msg(
						'pdfcreator-namespace-export-confirm-cancel'
					) ) ) {
						try {
							await request(
								source,
								'/' + encodeURIComponent(
									record.exportId
								) + '/namespaces/' +
									encodeURIComponent( namespaceId ) +
									'/cancel',
								'POST', {}
							);
							await refresh();
						} catch ( error ) {
							showError( error );
						}
					}
				}
			) );
		}
		if ( hasNamespaceId && namespaceTerminal &&
			namespace.state !== 'deleted'
		) {
			$actions.append( makeActionButton(
				mw.msg(
					'pdfcreator-namespace-export-delete-aria',
					namespaceName
				), 'trash', async () => {
					if ( await OO.ui.confirm( mw.msg(
						'pdfcreator-namespace-export-confirm-delete'
					) ) ) {
						try {
							await request(
								source,
								'/' + encodeURIComponent(
									record.exportId
								) + '/namespaces/' +
									encodeURIComponent( namespaceId ),
								'DELETE', {}
							);
							await refresh();
						} catch ( error ) {
							showError( error );
						}
					}
				}
			) );
		}
		if ( hasNamespaceId && namespace.state !== 'deleted' ) {
			$actions.append( makeActionButton(
				mw.msg(
					'pdfcreator-namespace-export-log-aria',
					namespaceName
				),
				'article', null, restLink(
					source, '/' + encodeURIComponent( record.exportId ) +
						'/namespaces/' +
						encodeURIComponent( namespaceId ) + '/log'
				)
			) );
		}
		const namespaceFiles = ( record.files || [] )
			.filter(
				( file ) => Number( file.namespaceId ) === namespaceId
			);
		namespaceFiles.forEach( ( file ) => {
			$actions.append( makeActionButton(
				mw.msg(
					'pdfcreator-namespace-export-download-aria',
					file.filename, namespaceName
				), 'download', null,
				restLink(
					source,
					'/' + encodeURIComponent( record.exportId ) +
						'/files/' + encodeURIComponent( file.fileId )
				)
			) );
		} );
		$row.append( $select, $source, $name, $created, $actions );
		return $row;
	}

	function renderRows() {
		visibleRows = Object.values( rowStore.getData() );
		$tbody.empty();
		if ( !visibleRows.length ) {
			$tbody.append( $( '<tr>' ).append(
				$( '<td>' ).attr( 'colspan', 5 ).addClass( 'pdfcreator-namespace-exports-empty' )
					.text( allRows.length ? mw.msg( 'pdfcreator-namespace-export-no-matches' ) :
						mw.msg( 'pdfcreator-namespace-export-empty-list' ) )
			) );
		} else {
			visibleRows.forEach( ( row ) => {
				$tbody.append( renderRecord( row.record, row.namespace, row.source ) );
			} );
		}
		updateBulkButtons();
	}

	const rowStoreEvents = {
		render: () => renderRows()
	};
	rowStore.connect( rowStoreEvents, { loaded: 'render' } );

	async function deleteSelectedRows() {
		const rows = allRows.filter( ( row ) => {
			const key = getRowKey(
				row.record, row.namespace, row.source
			);
			return key !== null && selectedRows.has( key ) &&
				canDeleteRow( row.record, row.namespace, row.source );
		} );
		if ( !rows.length ||
			!await OO.ui.confirm( mw.msg(
				'pdfcreator-namespace-export-confirm-delete-selected',
				rows.length
			) )
		) {
			return;
		}
		bulkDeleting = true;
		updateBulkButtons();
		const failures = [];
		for ( const row of rows ) {
			const namespaceId = Number(
				row.namespace.namespaceId
			);
			try {
				await request(
					row.source,
					'/' + encodeURIComponent(
						row.record.exportId
					) + '/namespaces/' +
						encodeURIComponent( namespaceId ),
					'DELETE', {}
				);
				selectedRows.delete( getRowKey(
					row.record, row.namespace, row.source
				) );
			} catch ( error ) {
				failures.push( error.message );
			}
		}
		bulkDeleting = false;
		await refresh();
		if ( failures.length ) {
			showError( mw.msg(
				'pdfcreator-namespace-export-delete-selected-errors',
				failures.length, rows.length
			) );
		} else {
			$feedback.text( mw.msg(
				'pdfcreator-namespace-export-delete-selected-success',
				rows.length
			) ).removeClass(
				'pdfcreator-namespace-exports-feedback-error'
			);
		}
	}

	let refreshing = false;
	async function refresh() {
		if ( refreshing ) {
			return;
		}
		refreshing = true;
		try {
			const results = await Promise.all(
				exportSources.map( async ( source ) => {
					try {
						return {
							source: source,
							response: await request( source, '' )
						};
					} catch ( error ) {
						return { source: source, error: error };
					}
				} )
			);
			availableSources = results.filter(
				( result ) => !result.error
			).map( ( result ) => result.source );
			const hasMultipleSources = availableSources.length > 1;
			$table.toggleClass(
				'pdfcreator-namespace-exports-table-single-source',
				!hasMultipleSources
			);
			externalFilter.sortWidget.optionInstances.sourceName
				.$element.toggle( hasMultipleSources );
			externalFilter.filterSelector.optionInstances.sourceName
				.$element.toggle( hasMultipleSources );
			$newButton.setDisabled(
				availableSources.length === 0
			);
			if ( availableSources.length ) {
				$feedback.text( '' ).removeClass(
					'pdfcreator-namespace-exports-feedback-error'
				);
			} else if ( results.length ) {
				showError( results[ 0 ].error );
			}
			allRows = [];
			results.filter( ( result ) => !result.error )
				.forEach( ( result ) => {
					const records = result.response &&
						result.response.exports || [];
					records.forEach( ( record ) => {
						const namespaces = Object.values(
							record.namespaces || {}
						).filter(
							( namespace ) => namespace.state !== 'deleted'
						);
						if ( !namespaces.length ) {
							namespaces.push( {
								namespaceName: mw.msg(
									'pdfcreator-namespace-export-fallback-name'
								),
								state: record.state,
								completedDocuments: 0,
								totalDocuments: 0,
								errors: []
							} );
						}
						namespaces.forEach( ( namespace ) => {
							allRows.push( makeStoreRow(
								record, namespace, result.source
							) );
						} );
					} );
				} );
			const rowsByKey = new Map( allRows.filter( ( row ) => row.rowKey !== null )
				.map( ( row ) => [ row.rowKey, row ] ) );
			selectedRows.forEach( ( key ) => {
				const row = rowsByKey.get( key );
				if ( !row || !canDeleteRow( row.record, row.namespace, row.source ) ) {
					selectedRows.delete( key );
				}
			} );
			rowStore.setData( allRows );
		} catch ( error ) {
			showError( error );
		} finally {
			refreshing = false;
		}
	}

	function openCreateDialog() {
		if ( !availableSources.length ) {
			return;
		}
		const dialog = new NamespaceExportDialog( {
			sources: availableSources,
			loadNamespaceOptions: loadNamespaceOptions,
			onStart: async ( source, namespaces ) => {
				await request( source, '', 'POST', { namespaces: namespaces } );
				await refresh();
			}
		} );
		const windowManager = new OO.ui.WindowManager();
		$( 'body' ).append( windowManager.$element );
		windowManager.addWindows( [ dialog ] );
		windowManager.openWindow( dialog ).closed.then( () => {
			windowManager.clearWindows();
			windowManager.$element.remove();
		} );
	}

	$newButton.on( 'click', openCreateDialog );
	$selectAllButton.on( 'click', () => {
		const eligibleRows = visibleRows.filter(
			( row ) => canDeleteRow( row.record, row.namespace, row.source )
		);
		const allSelected = eligibleRows.length > 0 && eligibleRows.every(
			( row ) => selectedRows.has(
				getRowKey( row.record, row.namespace, row.source )
			)
		);
		eligibleRows.forEach( ( row ) => {
			const key = getRowKey( row.record, row.namespace, row.source );
			if ( allSelected ) {
				selectedRows.delete( key );
			} else {
				selectedRows.add( key );
			}
		} );
		renderRows();
	} );
	$deleteSelectedButton.on( 'click', deleteSelectedRows );
	rowStore.load();
	async function initialize() {
		try {
			const response = await fetch( sourcesUrl, { credentials: 'same-origin', cache: 'no-store' } );
			const result = await readResponse( response );
			exportSources = ( result.sources || [] ).map( normalizeSource );
			await refresh();
			// Reload the table data every 5 seconds
			setInterval( refresh, 5000 );
		} catch ( error ) {
			showError( error );
		}
	}
	initialize();
}() );
