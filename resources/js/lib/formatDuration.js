export function formatDuration(totalMinutes) {
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;

    return [
        hours > 0 && `${hours} ${hours === 1 ? "hour" : "hours"}`,
        minutes > 0 && `${minutes} ${minutes === 1 ? "minute" : "minutes"}`,
    ].filter(Boolean).join(" ");
}
