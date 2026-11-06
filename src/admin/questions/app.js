/**
 * The question editor (design/QUESTIONS-DESIGNER.md QD-D07): the panel beside the table, on the kit, in the
 * Designer's split look — a side menu of sections (Question · Answer key · Scoring · Images and hint · Explanation ·
 * Metadata (AQ T1) · Advanced) and the section's fields, each saved as you go through the page's one saver (page-saver.js: one request
 * at a time, writes of one field coalesced, Undo, the save status, Keep mine / Take theirs), shared with the list.
 * Escape closes the editor and returns to the row.
 */
import {
	useCallback,
	useEffect,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import { SaveStatus } from '../course-builder/status';
import { SideMenu } from '../kit/frame';
import { Badge, Button } from '../kit/ui';
import { chromeUi, kitClass, KitIcon } from '../kit/chrome-kit';
import { undoLabel } from '../kit/undo';
import { questionPath } from './api';
import { typeLabel } from './helpers';
import { AnsweredNote, DeleteAnswered } from './answered';
import { PreviewDialog } from './preview';
import {
	AdvancedSection,
	ExplanationSection,
	KeySection,
	MediaSection,
	QuestionSection,
	ScoringSection,
} from './sections';
import { MetadataSection, SuspendedNote } from './metadata';

/** The sections (key, label). */
export const SECTIONS = [
	{ key: 'question', label: __( 'Question', 'rooster-lms' ) },
	{ key: 'key', label: __( 'Answer key', 'rooster-lms' ) },
	{ key: 'scoring', label: __( 'Scoring', 'rooster-lms' ) },
	{ key: 'media', label: __( 'Images and hint', 'rooster-lms' ) },
	{ key: 'explanation', label: __( 'Explanation', 'rooster-lms' ) },
	// AQ T1 (plan §4.3): expected time, variant family, a new calibration, Pro's extra fields.
	{ key: 'metadata', label: __( 'Metadata', 'rooster-lms' ) },
	{ key: 'advanced', label: __( 'Advanced', 'rooster-lms' ) },
];

/**
 * The editor.
 *
 * @param {Object} props        Props.
 * @param {Object} props.boot   The boot.
 * @param {Object} props.model  The model.
 * @param {Object} props.glue   The table glue (wireTree()).
 * @param {Object} props.saving The page's saver (usePageSaver()).
 * @return {Element} Editor.
 */
export default function App( { boot, model, glue, saving } ) {
	// Owner 2026-10-20: the Quizzes list's question rows open the designer on that question (boot.open).
	const [ uuid, setUuid ] = useState( () =>
		boot.open && model.get( boot.open ) ? String( boot.open ) : ''
	);
	const [ section, setSection ] = useState( 'question' );
	const [ confirm, setConfirm ] = useState( false );
	// Owner 2026-10-20: one question's preview (R396): the editor's tools, the row menu, P on a focused row.
	const [ preview, setPreview ] = useState( '' );
	const [ , bump ] = useReducer( ( x ) => x + 1, 0 );
	const { save, undo, top, status, saver, say } = saving;
	const panel = useRef( null );
	const uuidRef = useRef( '' );
	uuidRef.current = uuid;
	useEffect( () => model.subscribe( () => bump() ), [ model ] );

	const close = useCallback( () => {
		const was = uuidRef.current;
		setUuid( '' );
		if ( was && glue ) {
			glue.focusRow( was );
		}
	}, [ glue ] );

	// The glue opens and closes the editor (a row, Enter, the Add menu).
	useEffect( () => {
		if ( ! glue ) {
			return undefined;
		}
		glue.setApp( {
			open( next, focus ) {
				setUuid( String( next || '' ).toLowerCase() );
				setSection( 'question' );
				if ( focus ) {
					setTimeout( () => {
						const el =
							panel.current &&
							panel.current.querySelector(
								'.rl-qd-editor__title'
							);
						if ( el ) {
							el.focus();
						}
					}, 0 );
				}
			},
			close: () => setUuid( '' ),
			current: () => uuidRef.current,
			preview: ( next ) =>
				setPreview( String( next || '' ).toLowerCase() ),
		} );
		return () => glue.setApp( null );
	}, [ glue ] );

	/**
	 * Saves fields of the open question: optimistic in the model, then PATCH with the newest rev this page knows; the
	 * Undo puts the old values back the same way.
	 *
	 * @param {Object} fields Fields → values.
	 * @param {string} label  What changed (the Undo's label).
	 * @return {Promise<Object|null>} The answer.
	 */
	const patch = useCallback(
		( fields, label ) => {
			const id = uuidRef.current;
			const q = model.get( id );
			if ( ! q ) {
				return Promise.resolve( null );
			}
			const old = {};
			Object.keys( fields ).forEach( ( k ) => {
				old[ k ] = q[ k ];
			} );
			model.set( { ...q, ...fields } );
			const path = questionPath( boot.unit, id );
			return save( {
				method: 'PATCH',
				path,
				data: () => ( { ...fields, rev: model.rev( id ) } ),
				label,
				coalesce: id + ':' + Object.keys( fields ).sort().join( ',' ),
				undo: {
					method: 'PATCH',
					path,
					data: () => ( { ...old, rev: model.rev( id ) } ),
				},
				tab: id,
			} ).catch( () => {
				const now = model.get( id );
				if ( now ) {
					model.set( { ...now, ...old } );
				}
				return null;
			} );
		},
		[ boot.unit, model, save ]
	);

	/**
	 * AQ T1: a write without an Undo on the open question (a new calibration, a release), then the model follows.
	 *
	 * @param {Object} write {label, method, tail, data}.
	 * @return {Promise<Object|null>} The answer.
	 */
	const act = useCallback(
		( write ) => {
			const id = uuidRef.current;
			if ( ! model.get( id ) ) {
				return Promise.resolve( null );
			}
			return save( {
				label: write.label,
				method: write.method,
				path: questionPath( boot.unit, id ) + ( write.tail || '' ),
				data: () => write.data( model.rev( id ) ),
				tab: id,
			} )
				.then( ( answer ) => {
					if ( answer && answer.question ) {
						model.set( answer.question );
					}
					return answer;
				} )
				.catch( () => null );
		},
		[ boot.unit, model, save ]
	);

	// Escape closes; Ctrl/⌘+Z outside text fields undoes.
	const onKeyDown = ( e ) => {
		if ( 'Escape' === e.key && ! e.defaultPrevented ) {
			e.preventDefault();
			close();
		} else if (
			'z' === e.key.toLowerCase() &&
			( e.ctrlKey || e.metaKey ) &&
			! /^(INPUT|TEXTAREA|SELECT)$/.test( e.target.tagName ) &&
			! e.target.isContentEditable
		) {
			e.preventDefault();
			undo();
		}
	};

	const question = uuid ? model.get( uuid ) : null;
	const previewed = preview ? model.get( preview ) : null;
	const dialog = previewed ? (
		<PreviewDialog
			unit={ boot.unit }
			uuid={ preview }
			title={ sprintf(
				/* translators: %s: position of the question in its quiz. */
				__( 'Question %s', 'rooster-lms' ),
				String( previewed.position || '' )
			) }
			onClose={ () => setPreview( '' ) }
		/>
	) : null;
	if ( ! question ) {
		// On a chrome screen the kit's empty state (Ui::empty_state(): its inbox icon, the title, the text).
		const kit = !! chromeUi();
		return (
			<div
				className={ kitClass(
					'rl-qd-editor__empty rooster-lms-empty'
				) }
				ref={ panel }
			>
				{ dialog }
				{ kit && (
					<span
						className="rooster-admin-empty__icon"
						aria-hidden="true"
					>
						<KitIcon name="inbox" size={ 28 } />
					</span>
				) }
				<p
					className={
						kit
							? 'rooster-admin-empty__title'
							: 'rooster-lms-empty__title'
					}
				>
					{ __( 'Nothing open', 'rooster-lms' ) }
				</p>
				<p
					className={
						kit
							? 'rooster-admin-empty__text'
							: 'rooster-lms-empty__text'
					}
				>
					{ __(
						'Choose a question in the table (Enter opens it), or add one.',
						'rooster-lms'
					) }
				</p>
			</div>
		);
	}
	const quiz = model.quiz() || {};
	const ctx = {
		boot,
		model,
		question,
		quiz,
		patch,
		say,
		survey: Boolean( quiz.survey ),
		bank: Boolean( quiz.bank ),
		lang: boot.lang,
		// AQ T1: "this changes what the question asks" (AQ-D5) and the release of a suspended question (AQ-D17).
		newEpoch: () =>
			act( {
				label: __( 'Start a new calibration', 'rooster-lms' ),
				method: 'PATCH',
				data: ( rev ) => ( { new_epoch: true, rev } ),
			} ),
		release: () =>
			act( {
				label: __( 'Release a suspended question', 'rooster-lms' ),
				method: 'POST',
				tail: '/release',
				data: () => ( {} ),
			} ),
		// Owner 2026-10-20: an answered question is archived by a delete; ask first and say so.
		remove: () =>
			question.answered
				? setConfirm( true )
				: glue && glue.remove( question.uuid, false ),
	};
	const Section =
		{
			question: QuestionSection,
			key: KeySection,
			scoring: ScoringSection,
			media: MediaSection,
			explanation: ExplanationSection,
			metadata: MetadataSection,
			advanced: AdvancedSection,
		}[ section ] || QuestionSection;
	return (
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- the keys of the whole panel (Escape, Ctrl+Z).
		<div
			className="rl-qd-editor__panel rl-kit-frame"
			ref={ panel }
			onKeyDown={ onKeyDown }
		>
			<header className="rl-qd-editor__head">
				<h3 className="rl-qd-editor__title" tabIndex={ -1 }>
					<Badge tone="info">
						{ typeLabel( question.type || question.qtype ) }
					</Badge>{ ' ' }
					{ 'suspended' === question.state && (
						<>
							<Badge tone="warning" className="rl-qd-state">
								{ _x(
									'Suspended',
									'a question taken out of delivery',
									'rooster-lms'
								) }
							</Badge>{ ' ' }
						</>
					) }
					{ sprintf(
						/* translators: %s: position of the question in its quiz. */
						__( 'Question %s', 'rooster-lms' ),
						String( question.position || '' )
					) }
				</h3>
				<div className="rl-qd-editor__tools">
					<Button
						size="sm"
						variant="outline"
						className="rl-qd-editor__preview"
						onClick={ () => setPreview( question.uuid ) }
					>
						{ __( 'Preview', 'rooster-lms' ) }
					</Button>
					<SaveStatus
						view={ status.view }
						onRetry={ () => saver.retryNow() }
					/>
					{ /* Undo once there is a step to undo (the library's FR7: no control disabled without saying why). */ }
					{ top && (
						<Button
							size="sm"
							variant="ghost"
							onClick={ () => undo() }
							title={ undoLabel( top ) }
						>
							{ __( 'Undo', 'rooster-lms' ) }
						</Button>
					) }
					<Button
						size="sm"
						variant="outline"
						onClick={ close }
						aria-label={ __( 'Close the editor', 'rooster-lms' ) }
					>
						{ __( 'Close', 'rooster-lms' ) }
					</Button>
				</div>
			</header>
			<AnsweredNote key={ question.uuid } question={ question } />
			<SuspendedNote question={ question } release={ ctx.release } />
			<div className="rl-qd-split">
				<SideMenu
					items={ SECTIONS }
					current={ section }
					onSelect={ setSection }
					label={ __( 'Question sections', 'rooster-lms' ) }
				/>
				<section
					className="rl-qd-section"
					aria-label={
						( SECTIONS.find( ( s ) => s.key === section ) || {} )
							.label
					}
				>
					<Section { ...ctx } />
				</section>
			</div>
			{ dialog }
			{ confirm && (
				<DeleteAnswered
					number={ question.position || 0 }
					onClose={ () => setConfirm( false ) }
					onConfirm={ () => {
						setConfirm( false );
						if ( glue ) {
							glue.remove( question.uuid, false );
						}
					} }
				/>
			) }
		</div>
	);
}
