/**
 * The structure builder's serial queue: the shared kit's (src/admin/kit/queue.js, W2 cb0: moved there unchanged) with
 * the structure model's remapOps (tmp → real unit and type IDs in the waiting steps).
 */
import { createQueue as createKitQueue } from '../kit/queue';
import { remapOps } from './model';

export { RETRY_DELAYS, toStepError, coalesceSteps } from '../kit/queue';

/**
 * The queue (kit createQueue() with the structure model's remap).
 *
 * @param {Object} options Options of kit createQueue().
 * @return {Object} Queue.
 */
export function createQueue( options ) {
	return createKitQueue( { remap: remapOps, ...options } );
}
