/** The colour of how often money lasts, in percent of markets. */
export const oddsTone = (rate) => {
    if (rate >= 90) return 'text-fin-green-600';
    if (rate >= 75) return 'text-fin-gold-600';

    return 'font-bold text-fin-red-600';
};
