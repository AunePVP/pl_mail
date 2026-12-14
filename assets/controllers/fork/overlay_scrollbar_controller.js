import { Controller } from "@hotwired/stimulus";

/**
 * FORK (FORK.md 34): the reading pane's scrollbar floats over the mail.
 *
 * The pane's own scrollbar took six pixels of its width the moment a message
 * was taller than the pane, and gave them back when it was not: the message
 * moved to the left under the reader, and the reading frame, whose width that
 * is, was laid out and measured a second time for every mail that opened.
 *
 * So the native bar is given no room at all (`scrollbar-width: none`; the
 * pane still scrolls by wheel, keys and touch exactly as before) and a thumb
 * is drawn here instead, over the content: shown while the pane scrolls,
 * faded out a moment after it stops, and draggable while it is there.
 *
 * It lives beside the scroller, not in it — in a holder of no height just
 * above — so it neither scrolls away with the conversation nor is anything
 * the code that fills or morphs the conversation ever meets. Inline styles
 * rather than classes: the one rule that matters has to beat the stylesheet's
 * `* { scrollbar-width: thin }`, and the rest is six declarations.
 */
const IDLE_MS = 800;
const FADE_MS = 600;
const MIN_THUMB = 36;
const INSET = 3;

export default class extends Controller {
    static targets = ["scroller"];

    scrollerTargetConnected(scroller) {
        this.detach();

        this.scroller = scroller;
        scroller.style.scrollbarWidth = "none";

        this.holder = document.createElement("div");
        this.holder.setAttribute("aria-hidden", "true");
        this.holder.setAttribute("data-fork-overlay-scrollbar", "");
        this.holder.style.cssText = "position:relative;height:0;flex:none;z-index:10;pointer-events:none";

        this.thumb = document.createElement("div");
        this.thumb.setAttribute("data-fork-overlay-thumb", "");
        this.thumb.style.cssText = "position:absolute;top:0;right:2px;width:7px;border-radius:9999px;"
            + "background-color:rgb(var(--rgb-ink) / 0.45);opacity:0;pointer-events:none;touch-action:none;"
            + `transition:opacity ${FADE_MS}ms ease`;
        this.holder.appendChild(this.thumb);
        scroller.before(this.holder);

        this.onScroll = () => { this.place(); this.show(); };
        this.onEnter = () => { this.hovering = true; this.show(); };
        this.onLeave = () => { this.hovering = false; this.show(); };
        this.onDown = (event) => {
            event.preventDefault();
            this.dragging = { y: event.clientY, top: scroller.scrollTop };
            this.thumb.setPointerCapture(event.pointerId);
            this.show();
        };
        this.onMove = (event) => {
            if (!this.dragging) return;

            const room = scroller.clientHeight - 2 * INSET - this.thumb.offsetHeight;
            const range = scroller.scrollHeight - scroller.clientHeight;

            if (room > 0) scroller.scrollTop = this.dragging.top + (event.clientY - this.dragging.y) * range / room;
        };
        this.onUp = () => { this.dragging = null; this.show(); };

        scroller.addEventListener("scroll", this.onScroll, { passive: true });
        this.thumb.addEventListener("pointerenter", this.onEnter);
        this.thumb.addEventListener("pointerleave", this.onLeave);
        this.thumb.addEventListener("pointerdown", this.onDown);
        this.thumb.addEventListener("pointermove", this.onMove);
        this.thumb.addEventListener("pointerup", this.onUp);
        this.thumb.addEventListener("pointercancel", this.onUp);

        // The conversation grows as its frames report their heights, without
        // a scroll event: the thumb is put in its new place, and stays hidden.
        if (window.ResizeObserver) {
            this.sizes = new ResizeObserver(() => this.place());
            this.sizes.observe(scroller);
            if (scroller.firstElementChild) this.sizes.observe(scroller.firstElementChild);
        }

        this.place();
    }

    scrollerTargetDisconnected() {
        this.detach();
    }

    disconnect() {
        this.detach();
    }

    detach() {
        if (!this.scroller) return;

        clearTimeout(this.timer);
        this.scroller.removeEventListener("scroll", this.onScroll);
        this.scroller.style.scrollbarWidth = "";
        this.sizes?.disconnect();
        this.holder.remove();
        this.scroller = this.holder = this.thumb = this.sizes = null;
        this.dragging = null;
        this.hovering = false;
    }

    /** Where the thumb belongs, and whether there is anything to scroll at all. */
    place() {
        const { scrollTop, scrollHeight, clientHeight } = this.scroller;
        const range = scrollHeight - clientHeight;

        if (range <= 1) {
            this.thumb.style.display = "none";

            return;
        }

        const track = clientHeight - 2 * INSET;
        const size = Math.max(MIN_THUMB, Math.round(track * clientHeight / scrollHeight));
        const top = INSET + Math.round((track - size) * Math.min(1, Math.max(0, scrollTop / range)));

        this.thumb.style.display = "";
        this.thumb.style.height = `${size}px`;
        this.thumb.style.transform = `translateY(${top}px)`;
    }

    /** Seen now, and gone again a moment after the last reason to be seen. */
    show() {
        this.thumb.style.opacity = "1";
        this.thumb.style.pointerEvents = "auto";

        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            if (!this.thumb || this.dragging || this.hovering) return;

            this.thumb.style.opacity = "0";
            this.thumb.style.pointerEvents = "none";
        }, IDLE_MS);
    }
}
