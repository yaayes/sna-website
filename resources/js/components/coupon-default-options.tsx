import type { CouponScope } from '@/lib/coupon-scope';

function CouponOption({
    label,
    hint,
    checked,
    onChange,
}: {
    label: string;
    hint: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <label className="flex items-center gap-2 text-sm">
            <input
                type="checkbox"
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
                className="h-4 w-4 rounded"
            />
            <span>
                {label} <span className="text-muted-foreground">({hint})</span>
            </span>
        </label>
    );
}

export default function CouponDefaultOptions({
    scope,
    isDefault,
    isSentInEmail,
    onDefaultChange,
    onSentInEmailChange,
}: {
    scope: CouponScope;
    isDefault: boolean;
    isSentInEmail: boolean;
    onDefaultChange: (checked: boolean) => void;
    onSentInEmailChange: (checked: boolean) => void;
}) {
    if (scope === 'adhesion') {
        return (
            <CouponOption
                label="Coupon par défaut"
                hint="pré-rempli automatiquement dans le formulaire d'adhésion"
                checked={isDefault}
                onChange={onDefaultChange}
            />
        );
    }

    return (
        <>
            <CouponOption
                label="Appliqué par défaut"
                hint="pré-rempli automatiquement sur la page de renouvellement"
                checked={isDefault}
                onChange={onDefaultChange}
            />
            <CouponOption
                label="Envoyé par email"
                hint="inclus dans les emails de renouvellement"
                checked={isSentInEmail}
                onChange={onSentInEmailChange}
            />
        </>
    );
}
