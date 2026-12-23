/**
 * What a confirm says of the Operation Plans that use a strategy or an
 * outlook about to be removed: nothing when none do.
 *
 * `plans` is the list of their names each of them carries.
 */
export const plansWarning = (plans) => (plans?.length
    ? ` ${plans.length === 1 ? 'This plan uses it and goes' : 'These plans use it and go'} back to "as entered": ${plans.join(', ')}.`
    : '');
