const decimalPattern = /^([+-]?)(\d+)(?:\.(\d+))?$/;

export function formatNumeric(value) {
    const parts = decimalPattern.exec(String(value));
    if (!parts) throw new Error('Invalid decimal display value');

    const integer = parts[2].replace(/^0+(?=\d)/, '');
    const fraction = (parts[3] ?? '').replace(/0+$/, '');
    const isZero = integer === '0' && fraction === '';
    const sign = parts[1] === '-' && !isZero ? '-' : '';

    return sign + integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (fraction ? `.${fraction}` : '');
}

export function formatMoney(value, currency) {
    return `${formatNumeric(value)} ${currency}`;
}
