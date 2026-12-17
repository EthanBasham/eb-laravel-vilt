/*
 * Loan arithmetic for the forms, as Amortization does it on the server: an
 * annual percentage rate charged a twelfth a month.
 */

/** The level monthly payment that clears a loan over its term, to the cent. */
export const levelPayment = (amount, annualRate, months) => {
    if (!(amount > 0) || !(months > 0)) return null;

    const rate = (Number(annualRate) || 0) / 1200;
    const payment = rate === 0 ? amount / months : (amount * rate) / (1 - (1 + rate) ** -months);

    return Math.round(payment * 100) / 100;
};

/** How many monthly payments have come due by today, from the first ("YYYY-MM-DD"). */
export const paymentsDue = (firstPaymentOn, today = new Date()) => {
    if (!firstPaymentOn) return 0;

    const [year, month, day] = firstPaymentOn.split('-').map(Number);
    const months = (today.getFullYear() - year) * 12 + today.getMonth() + 1 - month;
    const lastDay = new Date(today.getFullYear(), today.getMonth() + 1, 0).getDate();

    return Math.max(0, months + (today.getDate() >= Math.min(day, lastDay) ? 1 : 0));
};

/** What is left owed after a number of payments, to the cent. */
export const balanceAfter = (amount, annualRate, payment, payments) => {
    const rate = (Number(annualRate) || 0) / 1200;
    let balance = Number(amount) || 0;

    for (let paid = 0; paid < payments && balance > 0; paid++) {
        balance = Math.max(0, balance * (1 + rate) - (Number(payment) || 0));
    }

    return Math.round(balance * 100) / 100;
};
