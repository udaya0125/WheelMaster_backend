import { useLayoutEffect, useRef } from 'react';
import './gift-voucher-preview.css';

function FittedText({ className, children }) {
    const container = useRef(null);
    const text = useRef(null);

    useLayoutEffect(() => {
        const box = container.current;
        const value = text.current;
        const fit = () => {
            value.style.removeProperty('font-size');
            let size = parseFloat(getComputedStyle(value).fontSize);

            while (value.getBoundingClientRect().height > box.getBoundingClientRect().height && size > 3) {
                size *= 0.92;
                value.style.fontSize = `${size}px`;
            }
        };

        fit();
        const resizeObserver = new ResizeObserver(fit);
        resizeObserver.observe(box);
        let active = true;
        document.fonts.ready.then(() => {
            if (active) fit();
        });

        return () => {
            active = false;
            resizeObserver.disconnect();
        };
    }, [children]);

    return (
        <div ref={container} className={`gift-voucher-preview__text ${className}`}>
            <p ref={text}>{children}</p>
        </div>
    );
}

export default function GiftVoucherPreview({
    title,
    duration,
    recipient,
    sender,
    message,
    code = 'Issued after payment',
    expiry = 'Shown on issue',
}) {
    return (
        <article className="gift-voucher-preview" aria-label="Wheelmaster gift voucher">
            <div className="gift-voucher-preview__card">
                <div className="gift-voucher-preview__hero">
                    <img className="gift-voucher-preview__logo" src="/images/logo.png" alt="Wheelmaster Driving Academy" />
                    <span className="sr-only">A gift of confidence. Drive with confidence.</span>
                    <FittedText className="gift-voucher-preview__title">{title || 'Choose a gift package'}</FittedText>
                    {duration ? (
                        <FittedText className="gift-voucher-preview__duration">{duration}</FittedText>
                    ) : (
                        <div className="gift-voucher-preview__empty-duration" aria-hidden="true" />
                    )}
                    <FittedText className="gift-voucher-preview__recipient">{recipient.trim() || 'For you'}</FittedText>
                    <span className="sr-only">With love, from</span>
                    <FittedText className="gift-voucher-preview__sender">{sender.trim() || 'Your name'}</FittedText>
                </div>

                {message.trim() ? (
                    <div className="gift-voucher-preview__note">
                        <div className="gift-voucher-preview__note-fill" aria-hidden="true" />
                        <p className="gift-voucher-preview__note-copy"><span className="sr-only">Message</span>{message.trim()}</p>
                    </div>
                ) : (
                    <div className="gift-voucher-preview__empty-note" aria-hidden="true" />
                )}

                <div className="gift-voucher-preview__footer">
                    <div className="gift-voucher-preview__code"><span className="sr-only">Voucher code</span>{code}</div>
                    <div className="gift-voucher-preview__expiry"><span className="sr-only">Valid until</span>{expiry}</div>
                    <p className="gift-voucher-preview__booking">
                        Book online at <a href="https://booking.wheelmasterdriving.com.au/" target="_blank" rel="noreferrer">booking.wheelmasterdriving.com.au</a>
                    </p>
                </div>
            </div>
        </article>
    );
}
