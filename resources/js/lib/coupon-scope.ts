export type CouponScope = 'adhesion' | 'renewal';

export const COUPON_SCOPE_LABELS: Record<CouponScope, string> = {
    adhesion: 'Adhésion',
    renewal: 'Renouvellement',
};

export const COUPON_SCOPE_DESCRIPTIONS: Record<CouponScope, string> = {
    adhesion: "Utilisable dans le formulaire d'adhésion (nouveaux membres).",
    renewal:
        "Utilisable lors du renouvellement d'une adhésion (membres existants).",
};

export const COUPON_SCOPE_DEFAULT_HINTS: Record<CouponScope, string> = {
    adhesion: "pré-rempli automatiquement dans le formulaire d'adhésion",
    renewal:
        'inclus automatiquement dans les emails et la page de renouvellement',
};

export const COUPON_SCOPES = Object.keys(COUPON_SCOPE_LABELS) as CouponScope[];
