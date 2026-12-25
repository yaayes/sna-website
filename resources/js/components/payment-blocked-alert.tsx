import { useEffect, useRef } from 'react';

type Props = {
    errors: object;
    processing: boolean;
};

/**
 * Says why no new payment was started. The page goes back to the top after each attempt, so the
 * message brings itself into view.
 */
export default function PaymentBlockedAlert({ errors, processing }: Props) {
    const ref = useRef<HTMLParagraphElement>(null);
    const message = (errors as { payment?: string }).payment;

    useEffect(() => {
        if (message && !processing) {
            ref.current?.scrollIntoView({ block: 'center' });
        }
    }, [message, processing]);

    if (!message) {
        return null;
    }

    return (
        <p
            ref={ref}
            role="alert"
            className="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800"
        >
            {message}
        </p>
    );
}
