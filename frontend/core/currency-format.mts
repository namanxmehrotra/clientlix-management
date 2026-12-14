export interface CurrencyFormatOptions {
  code: string;
  format_pattern?: string | null;
  fraction_digits?: number | null;
}

function getFractionDigits(options: CurrencyFormatOptions): number | undefined {
  const value = options.fraction_digits;

  return Number.isInteger(value) && value >= 0 && value <= 6 ? value : undefined;
}

export function indianLocale(code: string, locale?: string | string[]): string | string[] | undefined {
  if (code?.toUpperCase() !== 'INR') {
    return locale;
  }
  const first = Array.isArray(locale) ? locale[0] : (locale ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));
  return /^en\b/i.test(String(first ?? 'en')) ? 'en-IN' : locale;
}

export function formatCurrencyAmount(
  amount: number,
  options: CurrencyFormatOptions,
  locale?: string | string[],
): string {
  // Clientlix (Phase 10, #66): rupees in English group the Indian way, ₹12,34,567.50 (Currency Service moneyLocale()).
  locale = indianLocale(options.code, locale);
  const fractionDigits = getFractionDigits(options);
  const fractionOptions = fractionDigits === undefined ? {} : {
    minimumFractionDigits: fractionDigits,
    maximumFractionDigits: fractionDigits,
  };
  const pattern = options.format_pattern?.trim();

  if (!pattern || pattern.split('{amount}').length !== 2) {
    return new Intl.NumberFormat(locale, {
      style: 'currency',
      currency: options.code,
      currencyDisplay: 'narrowSymbol',
      ...fractionOptions,
    }).format(amount);
  }

  let decimalFractionOptions = fractionOptions;
  if (fractionDigits === undefined) {
    const currencyOptions = new Intl.NumberFormat(locale, {
      style: 'currency',
      currency: options.code,
    }).resolvedOptions();
    decimalFractionOptions = {
      minimumFractionDigits: currencyOptions.minimumFractionDigits,
      maximumFractionDigits: currencyOptions.maximumFractionDigits,
    };
  }

  const formattedAmount = new Intl.NumberFormat(locale, {
    style: 'decimal',
    ...decimalFractionOptions,
  }).format(amount);

  return pattern.replace('{amount}', formattedAmount);
}
