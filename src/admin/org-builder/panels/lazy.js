/**
 * SB-P: a Details tab whose body loads on first use (plan §6: the Levels pane's editors and other secondary editors
 * are split off with import(), keeping the main chunk within its budget). The chunk is named org-builder-<name>, so
 * Admin\Builder::register_script() registers it with its translations.
 */
import { Suspense, lazy } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * A panel component that renders the lazily loaded body with the same props.
 *
 * @param {Function} load () => import( … ).
 * @return {Function} Component.
 */
export default function lazyPanel( load ) {
	// eslint-disable-next-line @wordpress/no-unused-vars-before-return -- used by the returned component.
	const Body = lazy( load );
	return function LazyPanel( props ) {
		return (
			<Suspense
				fallback={
					<p className="rl-obp-meta" role="status">
						{ __( 'Loading…', 'rooster-lms' ) }
					</p>
				}
			>
				<Body { ...props } />
			</Suspense>
		);
	};
}
