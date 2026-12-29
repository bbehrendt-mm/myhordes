import {SecureStorage} from "./v2/security";

// Do not wait for the "load" event here. It is only fired once all images are loaded, so a single slow image would keep
// the page empty, and the ticket may expire in the meantime. The timeout makes sure that all other listeners run first.
document.addEventListener('DOMContentLoaded', () => setTimeout(() => {
    SecureStorage.acquire_token()
        .then(() => document.dispatchEvent(new Event('tokenExchangeCompleted')))
        .catch((e) => {
            if (e === 'no_ticket') {
                console.warn('No ticket.');
                document.dispatchEvent(new Event('tokenExchangeCompleted'));
            } else alert('Token exchange failure. Please reload the page.')
        })
    ;
}), {once: true, passive: true});
