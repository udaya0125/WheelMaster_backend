import { useEffect, useState } from "react";
import axios from "axios";
import { FiPackage } from "react-icons/fi";
import { formatDuration } from "@/lib/formatDuration";
import { FormModal, money } from "./VoucherPopup";

export default function VoucherSalePackagesModal({ onClose, onChange }) {
    const [catalog, setCatalog] = useState(null);
    const [loadAttempt, setLoadAttempt] = useState(0);
    const [savingId, setSavingId] = useState(null);
    const [error, setError] = useState("");
    const [status, setStatus] = useState("");

    useEffect(() => {
        const request = new AbortController();

        axios.get(route("ourvoucher.sale-packages.index"), { signal: request.signal })
            .then(({ data }) => setCatalog(data))
            .catch(() => {
                if (!request.signal.aborted) setError("Unable to load package settings.");
            });

        return () => request.abort();
    }, [loadAttempt]);

    const changeAvailability = async (packageOption, enabled) => {
        setSavingId(packageOption.id);
        setError("");
        setStatus("");

        try {
            const { data } = await axios.patch(
                route("ourvoucher.sale-packages.update", { price: packageOption.id }),
                { enabled },
            );
            setCatalog((current) => ({
                ...current,
                packages: current.packages.map((item) =>
                    item.id === packageOption.id ? { ...item, enabled: data.enabled } : item,
                ),
            }));
            setStatus(data.enabled
                ? `${packageOption.description} added to voucher sales.`
                : `${packageOption.description} removed from voucher sales.`);
            onChange();
        } catch (saveError) {
            setError(saveError.response?.data?.errors?.enabled?.[0] || "Unable to save the package setting.");
        } finally {
            setSavingId(null);
        }
    };

    return (
        <FormModal title="Voucher Package Settings" icon={<FiPackage />} onClose={onClose}>
            <p className="mb-4 text-sm text-slate-600">
                Choose which Book Now packages to sell at /gift-vouchers. Each change saves immediately.
            </p>
            {catalog && !catalog.purchases_enabled && (
                <p className="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
                    Online voucher purchases are currently paused.
                </p>
            )}
            {error && <p className="mb-3 rounded-lg bg-red-50 p-3 text-sm text-red-700" role="alert">{error}</p>}
            {!catalog && error && (
                <button
                    type="button"
                    className="font-medium text-indigo-700 underline"
                    onClick={() => { setError(""); setLoadAttempt((attempt) => attempt + 1); }}
                >
                    Retry
                </button>
            )}
            {!catalog && !error && <p className="text-sm text-slate-600" role="status">Loading packages…</p>}
            {catalog?.packages.length === 0 && <p className="text-sm text-slate-600">No online-bookable packages found.</p>}
            {catalog?.packages.length > 0 && (
                <div className="overflow-x-auto rounded-xl border border-slate-200">
                    <table className="w-full min-w-[20rem] text-left text-sm">
                        <thead className="bg-slate-50 text-slate-700">
                            <tr>
                                <th scope="col" className="px-3 py-3">Package</th>
                                <th scope="col" className="px-3 py-3">Price</th>
                                <th scope="col" className="px-3 py-3 text-center">Sell online</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-200">
                            {catalog.packages.map((option) => (
                                <tr key={option.id}>
                                    <th scope="row" className="px-3 py-3 font-medium text-slate-900">
                                        {option.description}
                                        <span className="block text-xs font-normal text-slate-600">
                                            {[option.category, formatDuration(option.duration_minutes)].filter(Boolean).join(" · ")}
                                        </span>
                                    </th>
                                    <td className="whitespace-nowrap px-3 py-3 text-slate-700">{money(option.price)}</td>
                                    <td className="px-3 py-3 text-center">
                                        <input
                                            type="checkbox"
                                            checked={option.enabled}
                                            disabled={savingId !== null}
                                            onChange={(event) => changeAvailability(option, event.target.checked)}
                                            aria-label={`Sell ${option.description} as a gift voucher`}
                                            className="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-600"
                                        />
                                        {savingId === option.id && <span className="block text-xs text-slate-600">Saving…</span>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <p role="status" className="mt-3 text-sm text-slate-600">{status}</p>
        </FormModal>
    );
}
