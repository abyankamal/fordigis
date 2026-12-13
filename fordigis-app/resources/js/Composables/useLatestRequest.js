/**
 * Guard "latest request wins" untuk operasi asinkron agar respons request lama
 * tidak menimpa state yang lebih baru.
 */
export function useLatestRequest() {
    let seq = 0;

    return {
        start() {
            return ++seq;
        },
        isCurrent(id) {
            return id === seq;
        },
        invalidate() {
            seq++;
        },
    };
}
