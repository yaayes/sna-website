import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    COUPON_SCOPE_DESCRIPTIONS,
    COUPON_SCOPE_LABELS,
    COUPON_SCOPES,
} from '@/lib/coupon-scope';
import type { CouponScope } from '@/lib/coupon-scope';

export default function CouponScopeSelect({
    value,
    onChange,
    error,
}: {
    value: CouponScope;
    onChange: (scope: CouponScope) => void;
    error?: string;
}) {
    return (
        <div className="space-y-2">
            <Label htmlFor="scope">Usage *</Label>
            <Select
                value={value}
                onValueChange={(scope) => onChange(scope as CouponScope)}
            >
                <SelectTrigger id="scope" className="w-full">
                    <SelectValue />
                </SelectTrigger>
                <SelectContent align="start">
                    {COUPON_SCOPES.map((scope) => (
                        <SelectItem key={scope} value={scope}>
                            {COUPON_SCOPE_LABELS[scope]}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <p className="text-xs text-muted-foreground">
                {COUPON_SCOPE_DESCRIPTIONS[value]}
            </p>
            {error && <p className="text-xs text-red-600">{error}</p>}
        </div>
    );
}
