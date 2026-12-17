/*
 * Loan arithmetic for the forms, as Amortization does it on the server: an
 * annual percentage rate charged a twelfth a month.
 */

import { moneyExact, percent } from './format';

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

const isoDate = (date) => date.toISOString().slice(0, 10);

/** When a loan closing on a day ("YYYY-MM-DD") is usually first paid: the 1st of the second month after. */
export const firstPaymentAfter = (closedOn) => {
    const [year, month] = closedOn.split('-').map(Number);

    return isoDate(new Date(Date.UTC(year, month + 1, 1)));
};

/*
 * What is wrong with a loan's figures, or ''. The terms are { amount, rate,
 * months, payment, firstPaymentOn, balance }, any of them blank.
 */

/** A payment that is not what the amount, rate and term come to. A few cents is rounding; a dollar is a figure that is wrong somewhere. */
export const paymentWarning = ({ amount, rate, months, payment }) => {
    const expected = levelPayment(Number(amount), rate, Number(months));

    return expected && payment && Math.abs(payment - expected) > 1
        ? `${moneyExact(amount)} at ${percent(rate, 3)} over ${months} months is ${moneyExact(expected)} a month, not ${moneyExact(payment)}. Check the amount, rate and term.`
        : '';
};

/** More owed than the payments due so far would leave. Less is only money paid ahead. */
export const balanceWarning = ({ amount, rate, payment, firstPaymentOn, balance }) => {
    if (!amount || !firstPaymentOn || balance === null || balance === '') return '';

    const made = paymentsDue(firstPaymentOn);
    const expected = balanceAfter(amount, rate, payment, made);

    return balance - expected > 100
        ? `After ${made} ${made === 1 ? 'payment' : 'payments'} about ${moneyExact(expected)} should be owed, less than the ${moneyExact(balance)} here. Check the amount borrowed.`
        : '';
};
