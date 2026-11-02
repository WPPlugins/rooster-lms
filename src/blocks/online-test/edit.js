import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Spinner,
	ToggleControl,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import ServerSideRender from '@wordpress/server-side-render';
import PostSelect from '../shared/post-select';
import metadata from './block.json';

function Placeholder() {
	return (
		<p>
			{ __(
				'The online test shows here: logged-in users take the quiz on this page, outside a course, and find their results in their account.',
				'rooster-lms'
			) }
		</p>
	);
}

/**
 * The quiz-level switch "Available as an online test" (R350 GET / PUT /quiz-posts/{post}/online-test).
 *
 * @param {Object} props
 * @param {number} props.postId Quiz post (any language; 0 = none).
 */
export function OnlineTestToggle( { postId } ) {
	const [ state, setState ] = useState( {
		loading: false,
		available: false,
		error: '',
		allowed: true,
	} );
	useEffect( () => {
		if ( ! postId ) {
			return;
		}
		setState( ( s ) => ( { ...s, loading: true, error: '' } ) );
		apiFetch( {
			path: '/rooster-lms/v1/quiz-posts/' + postId + '/online-test',
		} )
			.then( ( res ) =>
				setState( {
					loading: false,
					available: !! res.available,
					error: '',
					allowed: true,
				} )
			)
			.catch( ( e ) =>
				setState( {
					loading: false,
					available: false,
					error: ( e && e.message ) || '',
					allowed: false,
				} )
			);
	}, [ postId ] );
	if ( ! postId ) {
		return (
			<p>
				{ __(
					'Choose a quiz to make it available as an online test.',
					'rooster-lms'
				) }
			</p>
		);
	}
	if ( state.loading ) {
		return <Spinner />;
	}
	if ( ! state.allowed ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ state.error ||
					__( 'You may not change this quiz.', 'rooster-lms' ) }
			</Notice>
		);
	}
	const change = ( value ) => {
		setState( ( s ) => ( { ...s, loading: true, error: '' } ) );
		apiFetch( {
			path: '/rooster-lms/v1/quiz-posts/' + postId + '/online-test',
			method: 'PUT',
			data: { available: value },
		} )
			.then( ( res ) =>
				setState( {
					loading: false,
					available: !! res.available,
					error: '',
					allowed: true,
				} )
			)
			.catch( ( e ) =>
				setState( ( s ) => ( {
					...s,
					loading: false,
					error: ( e && e.message ) || '',
				} ) )
			);
	};
	return (
		<>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Available as an online test', 'rooster-lms' ) }
				help={ __(
					'Logged-in users can take this quiz on any page with the Online test block, outside a course. Their attempts and results are kept in their account.',
					'rooster-lms'
				) }
				checked={ state.available }
				onChange={ change }
			/>
			{ state.error && (
				<Notice status="error" isDismissible={ false }>
					{ state.error }
				</Notice>
			) }
		</>
	);
}

export default function Edit( { attributes, setAttributes, context } ) {
	const { quizPost } = attributes;
	const current = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return editor && editor.getCurrentPostType
			? {
					id: editor.getCurrentPostId(),
					type: editor.getCurrentPostType(),
			  }
			: { id: 0, type: '' };
	}, [] );
	const contextQuiz =
		context && context.postType === 'rooster_quiz' ? context.postId : 0;
	const pageQuiz = current.type === 'rooster_quiz' ? current.id : 0;
	const postId = quizPost || contextQuiz || pageQuiz || 0;
	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'rooster-lms' ) }>
					<PostSelect
						postType="rooster_quiz"
						label={ __( 'Quiz', 'rooster-lms' ) }
						emptyLabel={ __( 'The current quiz', 'rooster-lms' ) }
						value={ quizPost }
						onChange={ ( value ) =>
							setAttributes( { quizPost: value } )
						}
					/>
				</PanelBody>
				<PanelBody title={ __( 'Online test', 'rooster-lms' ) }>
					<OnlineTestToggle postId={ postId } />
				</PanelBody>
			</InspectorControls>
			<div { ...useBlockProps() }>
				<ServerSideRender
					block={ metadata.name }
					attributes={ attributes }
					EmptyResponsePlaceholder={ Placeholder }
				/>
			</div>
		</>
	);
}
