/**
 * EQ-B (EVENT-QR-PLAN §4a): "Material QR for the attendees" of a live course (Settings › Live) or a live lesson (the
 * lesson's Live form), through R395. Off by default; once on: the code (the PNG of the admin-post download), its short
 * link, Download PNG / SVG, Copy link, Show full screen and the day's scans. Nothing for objects that are not live
 * events or for users who may not manage them.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { ToggleField } from '../kit/fields';
import { ROUTES } from './contract';
import { kitClass } from '../kit/chrome-kit';

/**
 * The block.
 *
 * @param {Object}  props          Props.
 * @param {Object}  props.api      CourseBuilderApi.
 * @param {string}  props.kind     'course' or 'unit'.
 * @param {number}  props.id       Course or unit ID.
 * @param {boolean} props.readOnly Another language.
 * @return {Element|null} Block.
 */
export default function MaterialQr( { api, kind, id, readOnly } ) {
	const [ state, setState ] = useState( null );
	const [ copied, setCopied ] = useState( false );
	useEffect( () => {
		let live = true;
		if ( ! id ) {
			return undefined;
		}
		api.rest( ROUTES.R395( kind, id ) )
			.then( ( data ) => live && setState( data ) )
			.catch( () => live && setState( false ) );
		return () => {
			live = false;
		};
	}, [ api, kind, id ] );
	if ( ! state || ! state.can_manage || ( ! state.eligible && ! state.on ) ) {
		return null;
	}
	const copy = () => {
		const done = () => {
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		};
		if ( window.navigator.clipboard ) {
			window.navigator.clipboard.writeText( state.url ).then( done );
		}
	};
	return (
		<div className="rl-cb-material-qr">
			<ToggleField
				label={ __( 'Material QR', 'rooster-lms' ) }
				text={ __( 'Material QR for the attendees', 'rooster-lms' ) }
				name={ 'material-qr-' + kind }
				lang={ api.lang }
				readOnly={ readOnly }
				checked={ !! state.on }
				help={ __(
					'On: a code and a short link to put on a slide; the attendees open the material on their phones and tablets, and a scan during the session marks them present. Off: the link stops working (the same code comes back when you switch it on again).',
					'rooster-lms'
				) }
				onCommit={ ( on ) =>
					api
						.rest( ROUTES.R395( kind, id ), {
							method: 'PUT',
							data: { on },
						} )
						.then( setState )
				}
			/>
			{ state.on && (
				<div className="rl-cb-material-qr__card">
					<img
						className="rl-cb-material-qr__code"
						src={ state.png_url }
						alt={ __( 'Material QR code', 'rooster-lms' ) }
						width="180"
						height="180"
					/>
					<p>
						<code>{ state.url }</code>
					</p>
					<p className="rl-cb-links">
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ state.png_url }
						>
							{ __( 'Download PNG', 'rooster-lms' ) }
						</a>
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ state.svg_url }
						>
							{ __( 'Download SVG', 'rooster-lms' ) }
						</a>
						<button
							type="button"
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							onClick={ copy }
						>
							{ copied
								? __( 'Copied', 'rooster-lms' )
								: __( 'Copy link', 'rooster-lms' ) }
						</button>
						<a
							className={ kitClass(
								'rooster-lms-button rooster-lms-button--sm rooster-lms-button--outline'
							) }
							href={ state.show_url }
							target="_blank"
							rel="noreferrer"
						>
							{ __( 'Show full screen', 'rooster-lms' ) }
						</a>
					</p>
					<p className="rl-cb-muted">
						{ sprintf(
							/* translators: %s: number of scans. */
							_n(
								'Scanned %s time today.',
								'Scanned %s times today.',
								state.scans_today,
								'rooster-lms'
							),
							state.scans_today.toLocaleString()
						) }
					</p>
				</div>
			) }
		</div>
	);
}
