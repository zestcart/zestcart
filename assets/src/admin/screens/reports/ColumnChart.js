/**
 * Single-series column chart (SVG): one value per day/week/month.
 *
 * Columns are at most 24px wide with a 4px rounded end, square on the baseline,
 * on hairline gridlines. Each column's whole slot is its hover target; the tooltip
 * leads with the value. The table under the chart is the accessible view, so the
 * SVG itself is a labelled image.
 */
import { useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const HEIGHT = 240;
const PAD = { top: 12, right: 8, bottom: 28, left: 64 };

/** Clean axis steps: 1, 2, 2.5, 5 × 10^k, about four of them. */
function niceScale( min, max ) {
	const span = Math.max( max - min, 1 );
	const raw = span / 4;
	const mag = 10 ** Math.floor( Math.log10( raw ) );
	const step = [ 1, 2, 2.5, 5, 10 ].map( ( m ) => m * mag ).find( ( s ) => s >= raw );
	const lo = Math.floor( min / step ) * step;
	const hi = Math.max( Math.ceil( max / step ) * step, lo + step );
	const ticks = [];
	for ( let v = lo; v <= hi + step / 2; v += step ) {
		ticks.push( Math.round( v * 1e6 ) / 1e6 );
	}
	return { lo, hi, ticks };
}

/** Column path: rounded at the data end, square at the baseline (works for negative values too). */
function columnPath( x, w, y0, y1 ) {
	const h = Math.abs( y1 - y0 );
	const r = Math.min( 4, w / 2, h );
	if ( y1 <= y0 ) {
		return `M${ x },${ y0 }V${ y1 + r }Q${ x },${ y1 } ${ x + r },${ y1 }H${ x + w - r }Q${ x + w },${ y1 } ${ x + w },${ y1 + r }V${ y0 }Z`;
	}
	return `M${ x },${ y0 }V${ y1 - r }Q${ x },${ y1 } ${ x + r },${ y1 }H${ x + w - r }Q${ x + w },${ y1 } ${ x + w },${ y1 - r }V${ y0 }Z`;
}

/**
 * @param {Object}   props
 * @param {Array}    props.rows      Data rows.
 * @param {Function} props.value     row → number (minor units are fine; formatters decide).
 * @param {Function} props.label     row → x label (short).
 * @param {Function} props.format    number → full text for the tooltip.
 * @param {Function} props.axis      number → compact text for the y axis.
 * @param {Function} props.detail    row → secondary tooltip line.
 * @param {string}   props.title     What's plotted, for the image label.
 */
export default function ColumnChart( { rows, value, label, format, axis, detail, title } ) {
	const wrap = useRef( null );
	const [ width, setWidth ] = useState( 640 );
	const [ hover, setHover ] = useState( null );

	useLayoutEffect( () => {
		if ( wrap.current ) {
			setWidth( wrap.current.clientWidth || 640 );
		}
	}, [] );
	useEffect( () => {
		if ( ! wrap.current || typeof ResizeObserver === 'undefined' ) {
			return undefined;
		}
		const ro = new ResizeObserver( ( [ e ] ) => setWidth( Math.max( 280, Math.floor( e.contentRect.width ) ) ) );
		ro.observe( wrap.current );
		return () => ro.disconnect();
	}, [] );

	const values = rows.map( value );
	const { lo, hi, ticks } = niceScale( Math.min( 0, ...values ), Math.max( 0, ...values ) );
	const plotW = width - PAD.left - PAD.right;
	const plotH = HEIGHT - PAD.top - PAD.bottom;
	const y = ( v ) => PAD.top + ( ( hi - v ) / ( hi - lo ) ) * plotH;
	const band = plotW / Math.max( rows.length, 1 );
	const barW = Math.max( 2, Math.min( 24, band - 2 ) ); // ≥2px of surface between neighbours.
	const every = Math.max( 1, Math.ceil( rows.length / Math.max( 2, Math.floor( plotW / 72 ) ) ) );
	const best = values.length ? values.indexOf( Math.max( ...values ) ) : -1;
	const peakX = PAD.left + best * band + band / 2; // Near the right edge the label ends at the column instead of centring, so it isn't cut off.

	return (
		<div className="zc-chart" ref={ wrap } onPointerLeave={ () => setHover( null ) }>
			<svg width={ width } height={ HEIGHT } role="img" aria-label={ sprintf( /* translators: %s: title */ __( '%s: column chart. The same figures are in the table below.', 'zestcart' ), title ) }>
				{ ticks.map( ( t ) => (
					<g key={ t }>
						<line className={ t === 0 ? 'zc-chart__base' : 'zc-chart__grid' } x1={ PAD.left } x2={ width - PAD.right } y1={ y( t ) } y2={ y( t ) } />
						<text className="zc-chart__tick" x={ PAD.left - 8 } y={ y( t ) } dy="0.32em" textAnchor="end">{ axis( t ) }</text>
					</g>
				) ) }
				{ rows.map( ( row, i ) => {
					const v = values[ i ];
					const x = PAD.left + i * band + ( band - barW ) / 2;
					return (
						<g key={ i }>
							{ v !== 0 && <path className={ `zc-chart__col ${ hover === i ? 'is-hover' : '' }` } d={ columnPath( x, barW, y( 0 ), y( v ) ) } /> }
							{ i % every === 0 && (
								<text className="zc-chart__tick" x={ PAD.left + i * band + band / 2 } y={ HEIGHT - 8 } textAnchor="middle">{ label( row ) }</text>
							) }
							<rect
								className="zc-chart__hit"
								x={ PAD.left + i * band }
								y={ PAD.top }
								width={ band }
								height={ plotH }
								onPointerEnter={ () => setHover( i ) }
								onPointerMove={ () => hover !== i && setHover( i ) }
							/>
						</g>
					);
				} ) }
				{ best >= 0 && values[ best ] > 0 && hover === null && (
					<text
						className="zc-chart__peak"
						x={ peakX > width - PAD.right - 36 ? PAD.left + best * band + ( band + barW ) / 2 : peakX }
						y={ y( values[ best ] ) - 6 }
						textAnchor={ peakX > width - PAD.right - 36 ? 'end' : 'middle' }
					>
						{ axis( values[ best ] ) }
					</text>
				) }
			</svg>
			{ hover !== null && rows[ hover ] && (
				<div
					className="zc-chart__tip"
					style={ {
						left: Math.min( Math.max( PAD.left + hover * band + band / 2, 80 ), width - 80 ),
						top: Math.max( 0, y( Math.max( values[ hover ], 0 ) ) - 8 ),
					} }
				>
					<strong>{ format( values[ hover ] ) }</strong>
					<span>{ detail( rows[ hover ] ) }</span>
				</div>
			) }
		</div>
	);
}
