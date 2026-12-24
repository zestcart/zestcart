/**
 * Data table.
 *
 * @param {Object} props
 * @param {Array<{key: string, label: string, align?: 'left'|'right', width?: string, render?: Function}>} props.columns
 * @param {Array<Object>} props.rows   Each row needs an `id`.
 * @param {boolean} [props.loading]
 * @param {import('react').ReactNode} [props.empty] Shown when there are no rows.
 */
export default function DataTable( { columns, rows = [], loading = false, empty, onRowClick } ) {
	return (
		<div className="zc-table-wrap">
			<table className="zc-table">
				<thead>
					<tr>
						{ columns.map( ( c ) => (
							<th key={ c.key } style={ { width: c.width, textAlign: c.align || 'left' } } scope="col">
								{ c.label }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ loading &&
						[ 0, 1, 2 ].map( ( i ) => (
							<tr key={ `s${ i }` } className="zc-table__skeleton">
								{ columns.map( ( c ) => (
									<td key={ c.key }>
										<span className="zc-skeleton" />
									</td>
								) ) }
							</tr>
						) ) }
					{ ! loading &&
						rows.map( ( row ) => (
							<tr
								key={ row.id }
								className={ onRowClick ? 'is-clickable' : '' }
								onClick={ onRowClick ? () => onRowClick( row ) : undefined }
							>
								{ columns.map( ( c ) => (
									<td key={ c.key } style={ { textAlign: c.align || 'left' } }>
										{ c.render ? c.render( row ) : row[ c.key ] }
									</td>
								) ) }
							</tr>
						) ) }
				</tbody>
			</table>
			{ ! loading && rows.length === 0 && empty && <div className="zc-table__empty">{ empty }</div> }
		</div>
	);
}
