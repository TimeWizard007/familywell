export const WALLET_FORMATS = ['ean8', 'ean13', 'upca', 'upce', 'code128', 'code39', 'qr', 'datamatrix', 'aztec', 'pdf417'] as const;
export type WalletFormat = (typeof WALLET_FORMATS)[number];

export const WALLET_PRIMARY_FORMATS = ['code128', 'qr'] as const;
export const WALLET_MORE_FORMATS = WALLET_FORMATS.filter((format) => format !== 'code128' && format !== 'qr');

export function isWalletMoreFormat(value: string | null | undefined): value is WalletFormat {
    return !!value && (WALLET_MORE_FORMATS as readonly string[]).includes(value);
}

export const WALLET_DETECTOR_FORMATS = [
    'ean_8',
    'ean_13',
    'upc_a',
    'upc_e',
    'code_128',
    'code_39',
    'qr_code',
    'data_matrix',
    'aztec',
    'pdf417',
] as const;

const WRITER_FORMAT: Record<WalletFormat, 'EAN-8' | 'EAN-13' | 'UPC-A' | 'UPC-E' | 'Code128' | 'Code39' | 'QRCode' | 'DataMatrix' | 'Aztec' | 'PDF417'> = {
    ean8: 'EAN-8',
    ean13: 'EAN-13',
    upca: 'UPC-A',
    upce: 'UPC-E',
    code128: 'Code128',
    code39: 'Code39',
    qr: 'QRCode',
    datamatrix: 'DataMatrix',
    aztec: 'Aztec',
    pdf417: 'PDF417',
};

export function writerFormat(format: WalletFormat): (typeof WRITER_FORMAT)[WalletFormat] {
    return WRITER_FORMAT[format];
}

export function isWalletFormat(value: string | null | undefined): value is WalletFormat {
    return !!value && (WALLET_FORMATS as readonly string[]).includes(value);
}

export function detectorToWallet(format: string | null | undefined): WalletFormat | null {
    switch (format) {
        case 'ean_8':
        case 'ean8':
        case 'EAN8':
            return 'ean8';
        case 'ean_13':
        case 'ean13':
        case 'EAN13':
            return 'ean13';
        case 'upc_a':
        case 'upca':
        case 'UPCA':
            return 'upca';
        case 'upc_e':
        case 'upce':
        case 'UPCE':
            return 'upce';
        case 'code_128':
        case 'code128':
        case 'Code128':
            return 'code128';
        case 'code_39':
        case 'code_39_standard':
        case 'code39':
        case 'Code39':
            return 'code39';
        case 'qr_code':
        case 'qr':
        case 'QRCode':
            return 'qr';
        case 'data_matrix':
        case 'datamatrix':
        case 'DataMatrix':
            return 'datamatrix';
        case 'aztec':
        case 'aztec_code':
        case 'Aztec':
            return 'aztec';
        case 'pdf417':
        case 'PDF417':
            return 'pdf417';
        default:
            return null;
    }
}

export function digitsOnly(raw: string): string {
    return raw.replace(/[\s-]+/g, '');
}

function expandUpce(upce: string): string | null {
    if (!/^[01]\d{7}$/.test(upce)) return null;
    const ns = upce[0];
    const d = upce.slice(1, 7);
    const check = upce[7];
    const last = d[5];
    const body =
        last === '0' || last === '1' || last === '2'
            ? d[0] + d[1] + last + '0000' + d[2] + d[3] + d[4]
            : last === '3'
              ? d[0] + d[1] + d[2] + '00000' + d[3] + d[4]
              : last === '4'
                ? d[0] + d[1] + d[2] + d[3] + '00000' + d[4]
                : d[0] + d[1] + d[2] + d[3] + d[4] + '0000' + last;
    return ns + body + check;
}

export function compressUpce(raw: string): string | null {
    let digits = raw.replace(/\D+/g, '');
    if (digits.length === 13 && digits.startsWith('0')) digits = digits.slice(1);
    if (digits.length === 14 && digits.startsWith('00')) digits = digits.slice(2);
    if (/^[01]\d{7}$/.test(digits)) return digits;
    if (!/^[01]\d{11}$/.test(digits)) return null;
    const ns = digits[0];
    const body = digits.slice(1, 11);
    const check = digits[11];
    let data: string | null = null;
    if (['0', '1', '2'].includes(body[2]) && body.slice(3, 7) === '0000') {
        data = body[0] + body[1] + body[7] + body[8] + body[9] + body[2];
    } else if (body.slice(3, 8) === '00000' && body[2] !== '0') {
        data = body.slice(0, 3) + body.slice(8, 10) + '3';
    } else if (body.slice(4, 9) === '00000' && body[3] !== '0') {
        data = body.slice(0, 4) + body[9] + '4';
    } else if (body.slice(5, 9) === '0000' && !['0', '1', '2'].includes(body[9])) {
        data = body.slice(0, 5) + body[9];
    }
    if (!data) return null;
    const upce = ns + data + check;
    return expandUpce(upce) === digits ? upce : null;
}

function checkDigit(body: string): number {
    let sum = 0;
    const reversed = body.split('').reverse();
    for (let i = 0; i < reversed.length; i++) {
        const n = Number(reversed[i]);
        sum += i % 2 === 0 ? n * 3 : n;
    }
    return (10 - (sum % 10)) % 10;
}

function validCheck(digits: string): boolean {
    if (!/^\d{8,14}$/.test(digits)) return false;
    return checkDigit(digits.slice(0, -1)) === Number(digits.slice(-1));
}

export function canonicalizePayload(format: WalletFormat, raw: string): string | null {
    const trimmed = raw.trim();
    if (trimmed === '') return null;
    if (format === 'ean8' || format === 'ean13' || format === 'upca' || format === 'upce') {
        let digits = digitsOnly(trimmed);
        if (format === 'upca' && digits.length === 13 && digits.startsWith('0')) digits = digits.slice(1);
        if (format === 'upce') {
            const compressed = compressUpce(digits);
            if (!compressed) return null;
            digits = compressed;
            const expanded = expandUpce(digits);
            return expanded && validCheck(expanded) ? digits : null;
        }
        const expected = format === 'ean8' ? 8 : format === 'upca' ? 12 : 13;
        if (digits.length !== expected || !validCheck(digits)) return null;
        return digits;
    }
    if (format === 'code128') {
        return trimmed.length <= 80 && /^[\x20-\x7E]+$/.test(trimmed) ? trimmed : null;
    }
    if (format === 'code39') {
        return trimmed.length <= 48 && /^[0-9A-Z \-.$/+%]+$/.test(trimmed) ? trimmed : null;
    }
    return trimmed.length <= 512 ? trimmed : null;
}

export function walletShownValues(
    number: string | null | undefined,
    payload: string | null | undefined,
): {
    number: string | null;
    payload: string | null;
} {
    const cardNumber = number?.trim() ? number.trim() : null;
    const encoded = payload?.trim() ? payload.trim() : null;
    return {
        number: cardNumber,
        payload: encoded && encoded !== cardNumber ? encoded : null,
    };
}

export function payloadError(format: string, payload: string): string | null {
    if (!payload.trim() && !format) return null;
    if (!isWalletFormat(format)) return 'wallet.format_required';
    return canonicalizePayload(format, payload) ? null : 'wallet.code_invalid';
}
