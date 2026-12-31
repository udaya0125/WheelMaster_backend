import { useEffect, useRef, useState } from "react";
import axios from "axios";

export function useBookingVoucher(priceId, cartItems) {
    const [voucherCode, setVoucherCode] = useState("");
    const [validation, setValidation] = useState(null);
    const pendingRequest = useRef(null);
    const selection = JSON.stringify([priceId, cartItems?.map((item) => [
        item.price_id, item.reservation_date, item.start_time, item.duration_minutes,
    ])]);
    const current = validation?.selection === selection ? validation : null;

    useEffect(() => {
        setValidation((current) => current?.selection === selection ? current : null);
        return () => pendingRequest.current?.abort();
    }, [selection]);

    const removeVoucher = () => {
        pendingRequest.current?.abort();
        setVoucherCode("");
        setValidation(null);
    };

    const applyVoucher = async () => {
        if (!voucherCode.trim() || !priceId) return;

        pendingRequest.current?.abort();
        const request = new AbortController();
        pendingRequest.current = request;
        setValidation({ selection, status: "checking" });

        try {
            const { data } = await axios.post(route("vouchers.validate"), {
                code: voucherCode.trim(),
                price_id: priceId,
                ...(cartItems && { items: cartItems.map(({ price_id, duration_minutes }) => ({ price_id, duration_minutes })) }),
            }, { signal: request.signal });

            if (!request.signal.aborted) {
                setValidation({
                    selection,
                    code: data.code,
                    status: "valid",
                    message: "Voucher applied. No payment is due for this booking.",
                });
            }
        } catch (error) {
            if (!request.signal.aborted) {
                setValidation({
                    selection,
                    status: "invalid",
                    message: error.response?.data?.message || "Unable to validate the voucher. Please try again.",
                });
            }
        }
    };

    const handleVoucherError = (error) => {
        const message = error.response?.data?.errors?.voucher_code?.[0];
        if (message) setValidation({ selection, status: "invalid", message });
        return message;
    };

    return {
        voucherCode,
        setVoucherCode: (code) => {
            pendingRequest.current?.abort();
            setValidation(null);
            setVoucherCode(code);
        },
        voucherStatus: current?.status,
        voucherMessage: current?.message,
        voucherApplied: current?.status === "valid" ? current : null,
        applyVoucher,
        removeVoucher,
        handleVoucherError,
    };
}
