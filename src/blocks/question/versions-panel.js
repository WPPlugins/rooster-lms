/**
 * The Versions panel of a saved question (M4B-PLAN 10; R61; M4B-D22): every version, newest first, with its date,
 * author, what changed (answer key, type, points, options added or removed, saved as a new version), its answers,
 * learners and attempts in progress, and how often the live version's wording was edited; links to Regrade (this
 * question preselected) and to the Versions screen; and "Save as a new version", which raises the block's revision
 * so that the next save versions the question even without a key change (earlier answers keep today's wording).
 * R61 is read when the panel is first opened, and again after each save.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Modal,
	Notice,
	PanelBody,
	Spinner,
} from '@wordpress/components';
import { dispatch, useSelect } from '@wordpress/data';
import { dateI18n, getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { STORE_NAME } from '../shared/impact-store';
import { changeText, typeLabel } from '../shared/question-texts';

const ROUTES = '/rooster-lms/v1';

/**
 * Reads R61 of a question into the store.
 *
 * @param {number} questionId Question.
 */
function loadVersions( questionId ) {
	const store = dispatch( STORE_NAME );
	store.setVersionsStatus( questionId, 'loading' );
	apiFetch( { path: `${ ROUTES }/questions/${ questionId }/versions` } ).then(
		( data ) => store.setVersions( questionId, data ),
		() => store.setVersionsStatus( questionId, 'error' )
	);
}

/**
 * A UTC date-time of the server as a local date.
 *
 * @param {string|null} utc 'Y-m-d H:i:s' in UTC.
 * @return {string} Date.
 */
function dateOf( utc ) {
	if ( ! utc ) {
		return '';
	}
	try {
		const settings = getSettings();
		return dateI18n(
			( settings.formats && settings.formats.date ) || 'Y-m-d',
			`${ String( utc ).replace( ' ', 'T' ) }Z`
		);
	} catch ( e ) {
		return String( utc ).slice( 0, 10 );
	}
}

/**
 * A count with its noun.
 *
 * @param {number} n    Count.
 * @param {string} kind answers|learners|open.
 * @return {string} Text.
 */
function countText( n, kind ) {
	const v = Number( n ) || 0;
	switch ( kind ) {
		case 'answers':
			return sprintf(
				/* translators: %s: number of answers. */
				_n( '%s answer', '%s answers', v, 'rooster-lms' ),
				v
			);
		case 'learners':
			return sprintf(
				/* translators: %s: number of learners. */
				_n( '%s learner', '%s learners', v, 'rooster-lms' ),
				v
			);
		default:
			return sprintf(
				/* translators: %s: number of attempts in progress. */
				_n(
					'%s attempt in progress',
					'%s attempts in progress',
					v,
					'rooster-lms'
				),
				v
			);
	}
}

/**
 * One version's line.
 *
 * @param {Object}  props
 * @param {Object}  props.version  R61 version.
 * @param {boolean} props.current  Whether it is the version in use.
 * @param {Object}  props.reworded R61 reworded {count, last_at}.
 */
function VersionRow( { version, current, reworded } ) {
	const changes = Array.isArray( version.changes ) ? version.changes : [];
	const what =
		changes.length === 0
			? __( 'first version', 'rooster-lms' )
			: changes.map( changeText ).join( ', ' );
	const counts = [
		countText( version.answers, 'answers' ),
		countText( version.learners, 'learners' ),
	];
	if ( Number( version.open ) > 0 ) {
		counts.push( countText( version.open, 'open' ) );
	}
	return (
		<li
			className={ `rooster-lms-versions__row${
				current ? ' is-current' : ''
			}` }
			data-version={ version.version_no }
		>
			<strong>
				{ sprintf(
					/* translators: %s: version number. */
					__( 'Version %s', 'rooster-lms' ),
					String( version.version_no )
				) }
			</strong>
			{ current && (
				<span className="rooster-lms-versions__current">
					{ ' ' }
					{ __( '(in use)', 'rooster-lms' ) }
				</span>
			) }
			<br />
			<span>
				{ [
					dateOf( version.created_at ),
					version.created_by && version.created_by.name
						? sprintf(
								/* translators: %s: the author's name. */
								__( 'by %s', 'rooster-lms' ),
								version.created_by.name
						  )
						: '',
				]
					.filter( Boolean )
					.join( ' · ' ) }
			</span>
			<br />
			<span>
				{ sprintf(
					/* translators: 1: what changed (e.g. answer key, points), 2: the question type. */
					__( 'Changed: %1$s. Type: %2$s.', 'rooster-lms' ),
					what,
					typeLabel( version.type )
				) }
			</span>
			<br />
			<span>{ counts.join( ' · ' ) }</span>
			{ current && reworded && Number( reworded.count ) > 0 && (
				<>
					<br />
					<span>
						{ sprintf(
							/* translators: %s: number of wording edits. */
							_n(
								'Wording edited %s time while in use',
								'Wording edited %s times while in use',
								Number( reworded.count ),
								'rooster-lms'
							),
							String( reworded.count )
						) }
					</span>
				</>
			) }
			{ version.exact === false && (
				<>
					<br />
					<span className="rooster-lms-versions__inexact">
						{ __(
							'Recorded before version snapshots were kept',
							'rooster-lms'
						) }
					</span>
				</>
			) }
		</li>
	);
}

/**
 * The panel.
 *
 * @param {Object}   props
 * @param {Object}   props.question     R60 question (id, version_no, versions, earlier, open, versions_url, regrade_url).
 * @param {number}   props.revision     The block's revision attribute.
 * @param {Function} props.onNewVersion Raises the revision.
 */
export default function VersionsPanel( { question, revision, onNewVersion } ) {
	const [ opened, setOpened ] = useState( false );
	const [ confirming, setConfirming ] = useState( false );
	const [ bumped, setBumped ] = useState( false );
	const id = question ? question.id : 0;
	const { data, status } = useSelect(
		( sel ) => ( {
			data: sel( STORE_NAME ).getVersions( id ),
			status: sel( STORE_NAME ).getVersionsStatus( id ),
		} ),
		[ id ]
	);
	useEffect( () => {
		if ( opened && id > 0 && status === 'idle' ) {
			loadVersions( id );
		}
	}, [ opened, id, status ] );
	const versionNo = question ? question.version_no : 0;
	useEffect( () => {
		// A save wrote the new version (R60 read again after it).
		setBumped( false );
	}, [ versionNo ] );
	if ( ! question ) {
		return null;
	}
	const earlier = question.earlier || {};
	const toRegrade =
		( Number( earlier.regradable ) || 0 ) +
		( Number( earlier.partly ) || 0 );
	const versions =
		data && Array.isArray( data.versions ) ? data.versions : [];
	return (
		<PanelBody
			title={ __( 'Versions', 'rooster-lms' ) }
			initialOpen={ false }
			onToggle={ ( next ) => setOpened( next ) }
			className="rooster-lms-versions"
		>
			<p>
				{ sprintf(
					/* translators: 1: the version in use, 2: number of versions. */
					_n(
						'Version %1$s is in use (%2$s version in all).',
						'Version %1$s is in use (%2$s versions in all).',
						Number( question.versions ) || 0,
						'rooster-lms'
					),
					String( question.version_no ),
					String( question.versions )
				) }
			</p>
			{ status === 'loading' && <Spinner /> }
			{ status === 'error' && (
				<Notice status="warning" isDismissible={ false }>
					{ __( 'The versions could not be loaded.', 'rooster-lms' ) }
				</Notice>
			) }
			{ versions.length > 0 && (
				<ol className="rooster-lms-versions__list">
					{ versions.map( ( v ) => (
						<VersionRow
							key={ v.id }
							version={ v }
							current={ v.version_no === data.current_version_no }
							reworded={ data.reworded }
						/>
					) ) }
				</ol>
			) }
			<p className="rooster-lms-versions__links">
				{ toRegrade > 0 && question.regrade_url && (
					<>
						<Button variant="link" href={ question.regrade_url }>
							{ __( 'Regrade earlier answers', 'rooster-lms' ) }
						</Button>
						<br />
					</>
				) }
				{ question.versions_url && (
					<Button variant="link" href={ question.versions_url }>
						{ __( 'Open the versions screen', 'rooster-lms' ) }
					</Button>
				) }
			</p>
			{ bumped ? (
				<p>
					{ __(
						'Saving the quiz creates a new version of this question.',
						'rooster-lms'
					) }
				</p>
			) : (
				<Button
					variant="secondary"
					onClick={ () => setConfirming( true ) }
				>
					{ __( 'Save as a new version…', 'rooster-lms' ) }
				</Button>
			) }
			{ confirming && (
				<Modal
					title={ __( 'Save as a new version', 'rooster-lms' ) }
					onRequestClose={ () => setConfirming( false ) }
					size="small"
				>
					<p>
						{ __(
							'The next save creates a new version of this question, even if its answer key does not change. Earlier answers keep the current wording.',
							'rooster-lms'
						) }
					</p>
					<div className="rooster-lms-modal__buttons">
						<Button
							variant="tertiary"
							onClick={ () => setConfirming( false ) }
						>
							{ __( 'Cancel', 'rooster-lms' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => {
								onNewVersion( ( Number( revision ) || 0 ) + 1 );
								setBumped( true );
								setConfirming( false );
							} }
						>
							{ __( 'Create a new version', 'rooster-lms' ) }
						</Button>
					</div>
				</Modal>
			) }
		</PanelBody>
	);
}
