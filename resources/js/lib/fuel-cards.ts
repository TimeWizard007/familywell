import { appLocale, type TFn } from '@/lib/i18n';
import { money } from '@/lib/money';

export type FuelCardPeriod = {
    id: number;
    startsOn: string;
    endsOn: string;
    billingStartDay: number;
    currency: string;
    volumeUnit: string;
    fundingSource: string;
    moneyLimitMinor: number | null;
    volumeLimitNl: number | null;
    rolloverMoney: boolean;
    rolloverVolume: boolean;
    rolloverInMoneyMinor: number;
    rolloverInVolumeNl: number;
    moneyAvailableMinor: number | null;
    volumeAvailableNl: number | null;
    moneyUsedMinor: number;
    volumeUsedNl: number;
    moneyRemainingMinor: number | null;
    volumeRemainingNl: number | null;
    moneyOverspendMinor: number;
    volumeOverspendNl: number;
    unresolvedMoney: number;
    closed: boolean;
};

export type FuelCard = {
    id: number;
    name: string;
    description: string | null;
    icon: string | null;
    color: string | null;
    assignedUserId: number | null;
    vehicleId: number | null;
    archived: boolean;
    currency: string;
    volumeUnit: string;
    fundingSource: 'personal' | 'employer';
    billingStartDay: number;
    moneyLimitMinor: number | null;
    volumeLimitNl: number | null;
    rolloverMoney: boolean;
    rolloverVolume: boolean;
    notifyEnabled: boolean;
    notify80: boolean;
    notify90: boolean;
    notify100: boolean;
    notifyExceeded: boolean;
    notifyRenewed: boolean;
    notifyPreRenewal: boolean;
    currentPeriod?: FuelCardPeriod;
};

export type FuelCardAdjustment = {
    id: number;
    periodId: number;
    actorId: number | null;
    moneyLimitMinorBefore: number | null;
    moneyLimitMinorAfter: number | null;
    volumeLimitNlBefore: number | null;
    volumeLimitNlAfter: number | null;
    reason: string | null;
    createdAt: string | null;
};

export const NL_PER_UNIT: Record<string, number> = {
    l: 1_000_000_000,
    us_gal: 3_785_411_784,
    imp_gal: 4_546_090_000,
};

export const volumeFromNl = (nl: number, unit: string): number => nl / (NL_PER_UNIT[unit] ?? NL_PER_UNIT.l);

export const volumeLimitInput = (nl: number, unit: string): string => {
    const n = volumeFromNl(nl, unit);
    return String(Math.round(n * 1000) / 1000);
};

export const volumeTextCard = (nl: number, unit: string, t?: TFn): string => {
    const n = volumeFromNl(nl, unit);
    return `${new Intl.NumberFormat(appLocale(), { maximumFractionDigits: 2 }).format(n)} ${unitLabel(unit, t)}`;
};

export const unitLabel = (unit: string, t?: TFn): string => {
    if (t) {
        if (unit === 'us_gal') return t('vehicles.fuel_card_unit_us');
        if (unit === 'imp_gal') return t('vehicles.fuel_card_unit_imp');
        return t('vehicles.fuel_card_unit_l');
    }
    return unit === 'us_gal' ? 'US gal' : unit === 'imp_gal' ? 'imp gal' : 'L';
};

export const moneyMinor = (minor: number, currency: string): string => money(minor, currency);

export type AxisTone = 'normal' | 'watch' | 'high' | 'over';

export const axisTone = (used: number, available: number | null): AxisTone => {
    if (available == null || available <= 0) return 'normal';
    const pct = (used / available) * 100;
    if (pct >= 100) return 'over';
    if (pct >= 90) return 'high';
    if (pct >= 80) return 'watch';
    return 'normal';
};

export const axisPercent = (used: number, available: number | null): number | null => {
    if (available == null || available <= 0) return null;
    return Math.round((used / available) * 1000) / 10;
};

export const toneClass = (tone: AxisTone): string =>
    tone === 'over'
        ? 'bg-destructive'
        : tone === 'high'
          ? 'bg-orange-500'
          : tone === 'watch'
            ? 'bg-yellow-500'
            : 'bg-primary';

export const statusLabel = (t: TFn, tone: AxisTone, unlimited: boolean): string => {
    if (unlimited) return t('vehicles.fuel_card_unlimited');
    if (tone === 'over') return t('vehicles.fuel_card_status_over');
    if (tone === 'high') return t('vehicles.fuel_card_status_90');
    if (tone === 'watch') return t('vehicles.fuel_card_status_80');
    return t('vehicles.fuel_card_status_ok');
};

export const renewsOn = (endsOn: string): string => {
    const d = new Date(`${endsOn}T00:00:00`);
    d.setDate(d.getDate() + 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

const clampDay = (year: number, month: number, startDay: number): number => {
    const last = new Date(year, month, 0).getDate();
    return Math.min(Math.max(1, startDay), last);
};

export const billingPeriodContaining = (isoDate: string, startDay: number): { startsOn: string; endsOn: string; renewsOn: string } => {
    const [y, m, d] = isoDate.split('-').map(Number);
    const thisStartDay = clampDay(y, m, startDay);
    let startY = y;
    let startM = m;
    if (d < thisStartDay) {
        startM -= 1;
        if (startM < 1) {
            startM = 12;
            startY -= 1;
        }
    }
    const startsOn = `${startY}-${String(startM).padStart(2, '0')}-${String(clampDay(startY, startM, startDay)).padStart(2, '0')}`;
    let nextM = startM + 1;
    let nextY = startY;
    if (nextM > 12) {
        nextM = 1;
        nextY += 1;
    }
    const nextStart = `${nextY}-${String(nextM).padStart(2, '0')}-${String(clampDay(nextY, nextM, startDay)).padStart(2, '0')}`;
    const endDate = new Date(`${nextStart}T00:00:00`);
    endDate.setDate(endDate.getDate() - 1);
    const endsOn = `${endDate.getFullYear()}-${String(endDate.getMonth() + 1).padStart(2, '0')}-${String(endDate.getDate()).padStart(2, '0')}`;
    return { startsOn, endsOn, renewsOn: nextStart };
};
