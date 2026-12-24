import { money } from './format';

/**
 * How a plan's money lasts until 59½, in words. `bridge` is what
 * OperationPlanBoard::bridge() gives, or null for a plan that retires later.
 */
export const reachesPenaltyFree = (bridge) => bridge !== null && bridge.gone_at_age === null;

/** "$600,000 taken early, with $60,000 of penalties", or '' if none is. */
export const takenEarly = (bridge) => {
    if (!bridge || bridge.early < 1) return '';

    return `${money(bridge.early)} taken early, with ${money(bridge.penalties)} of penalties`;
};
