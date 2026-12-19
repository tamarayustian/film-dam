import type { ReviewEvent } from './types';

/**
 * Cards can only be uploaded while the event is collecting/reviewing and the
 * lead has not closed cards yet. Matches backend createBatch validation.
 */
export function isEventWritableForUpload(
  event: Pick<ReviewEvent, 'status' | 'cards_closed_at'>,
): boolean {
  return (
    (event.status === 'collecting' || event.status === 'reviewing') &&
    !event.cards_closed_at
  );
}
