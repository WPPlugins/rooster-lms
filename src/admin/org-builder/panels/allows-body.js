/**
 * SB-P: the Allows tab of a unit or section — what its type (type mode) or its level (levels mode) allows, and the
 * types it may contain; editing it edits the type for every unit of that type ("These are the rules of every
 * Department (14 units)", §2.1). Organisation managers edit (manage_org), everyone else reads.
 */
import { __ } from '@wordpress/i18n';
import { Empty } from './ui';
import RulesEditor from './rules';
import { modelOf, ruleOf, unitById, useApi } from './common';

/**
 * The tab.
 *
 * @param {Object} props      PanelProps.
 * @param {Object} props.node Node.
 * @return {Element} Tab.
 */
export default function AllowsPanel( props ) {
	const api = useApi( props );
	const model = modelOf( api );
	const { node } = props;
	const unit =
		( node && unitById( model, node.id ) ) || ( node && node.data );
	const rule = ruleOf( model, unit );
	if ( ! rule ) {
		return (
			<div className="rl-obp-panel rl-obp-panel--allows">
				<Empty
					title={ __( 'No type yet', 'rooster-lms' ) }
					text={ __(
						'Choose its type in Details: the type decides what it allows.',
						'rooster-lms'
					) }
				/>
			</div>
		);
	}
	return (
		<div className="rl-obp-panel rl-obp-panel--allows">
			<RulesEditor api={ api } rule={ rule } />
		</div>
	);
}
