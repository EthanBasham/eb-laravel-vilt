/**
 * The names a flow's schedule is chosen by. Months and days of the month are
 * numbered from 1, days of the week from 0 (Sunday), as Flow::SCHEDULE_FIELDS
 * stores them.
 */
export const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
    .map((long) => ({ long, short: long.slice(0, 3) }));

export const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

// February has its 29th, for leap years.
export const daysInMonth = (month) => new Date(2024, month, 0).getDate();

export const ordinal = (day) => {
    const tens = day % 100;
    const suffix = tens >= 11 && tens <= 13 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] ?? 'th');

    return `${day}${suffix}`;
};

export const DEFAULT_QUARTER_MONTHS = [3, 6, 9, 12];
