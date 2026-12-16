import { Controller } from "@hotwired/stimulus";

/**
 * FORK (FORK.md 30): reload the Turbo Frame this element stands in after a
 * few seconds — the Projektakte section under Admin → Integrations, while
 * mails are waiting to be sent, so the count and the progress move on their
 * own. The server leaves this controller out once nothing waits, which ends
 * the loop; leaving the page disconnects it.
 */
export default class extends Controller {
    static values = { seconds: { type: Number, default: 5 } };

    connect() {
        this.timer = setTimeout(() => {
            const frame = this.element.closest("turbo-frame");

            if (frame !== null && document.visibilityState !== "hidden") {
                frame.reload();
            } else if (frame !== null) {
                // In a background tab: try again once it is looked at.
                this.onVisible = () => frame.reload();
                document.addEventListener("visibilitychange", this.onVisible, { once: true });
            }
        }, this.secondsValue * 1000);
    }

    disconnect() {
        clearTimeout(this.timer);

        // FORK (FORK.md 37): a wait for the tab to be looked at outlived the
        // frame it was for — the section reloaded meanwhile, or the page was
        // left — and reloaded it once more, or a frame no longer on the page.
        if (this.onVisible) {
            document.removeEventListener("visibilitychange", this.onVisible);
            this.onVisible = null;
        }
    }
}
