export type PricingSettingKind = 'vip' | 'sun';

/** String-only formatting: never round a submitted or historical decimal. */
export function settingDisplay(value: string, kind: PricingSettingKind) {
    const scale = kind === 'vip' ? 1 : 2;
    const match = /^(\d+)(?:\.(\d+))?$/.exec(value);
    if (!match) return { text: value, legacy: true };
    const integer = match[1].replace(/^0+(?=\d)/, '');
    const fraction = match[2] ?? '';
    const limit = kind === 'vip' ? 100n : 10n;
    const outside =
        BigInt(integer) > limit ||
        (BigInt(integer) === limit && /[1-9]/.test(fraction)) ||
        (kind === 'sun' &&
            BigInt(integer) === 0n &&
            !/[1-9]/.test(fraction.slice(0, 2)));
    const legacy = outside || /[1-9]/.test(fraction.slice(scale));
    return {
        text: legacy
            ? value
            : `${integer}.${fraction.slice(0, scale).padEnd(scale, '0')}`,
        legacy,
    };
}

/** Only pad valid new input. Invalid/incomplete input must remain visible for correction. */
export function settingInput(value: string, kind: PricingSettingKind): string {
    const pattern =
        kind === 'vip' ? /^\d+(?:\.\d{1})?$/ : /^\d+(?:\.\d{1,2})?$/;
    if (!pattern.test(value)) return value;
    return settingDisplay(value, kind).text;
}
