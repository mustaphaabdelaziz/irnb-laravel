// A signed amount with its sign first: "-200,00" for a deduction, "+300,00"
// for a bonus. `format` formats the unsigned number. Show the result in an
// LTR isolate (<bdi dir="ltr">) so an RTL page keeps the sign in front.
export function signedMoney(value, format) {
    const n = Number(value || 0);
    if (n === 0) return format(0);

    return (n < 0 ? '-' : '+') + format(Math.abs(n));
}
