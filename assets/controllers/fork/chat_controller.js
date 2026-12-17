import { Controller } from "@hotwired/stimulus";

/**
 * FORK (FORK.md 39): the chat with one person (templates/fork/chat/_chat.html.twig).
 *
 * Opens at the bottom, where the newest mail is. Four things on top of that:
 *
 *  - `jump`        scrolls to a bubble by its message id and flashes it, which is
 *                  what the reference strip at the top of a reply does.
 *  - `toggleText`  clamps a long text to 12 lines or opens it. The "Mehr" button
 *                  exists in every bubble and is shown only when the text really
 *                  overflows, which is known only once it is laid out — so it is
 *                  measured when a bubble connects and when the pane's width
 *                  changes (a narrower pane makes more text overflow).
 *  - `older`       fetches the page above and prepends it without moving what
 *                  the reader is looking at.
 *  - `toggleFull`  loads the whole mail under its bubble, once, and then only
 *                  shows and hides it.
 *
 * The scroller is the one that carries data-fork--chat-target="scroller"; the
 * floating scrollbar (fork--overlay-scrollbar) is a sibling controller on the
 * same root and knows nothing of this one.
 */
export default class extends Controller {
    static targets = ["scroller", "items", "older", "olderRow", "text", "readForm"];

    static values = {
        /** app_fork_chat_show for this person; `before` is added to it. */
        olderUrl: String,
        /** Classes put on a bubble while it flashes. */
        flashClass: { type: String, default: "ring-2 ring-accent" },
        /** The class that clamps a text; it is also what "Weniger" puts back. */
        clampClass: { type: String, default: "line-clamp-[12]" },
        /** Translated words: more, less, whole, hideWhole, loading, failed, older, olderLoading. */
        labels: { type: Object, default: {} },
    };

    connect() {
        this._flashTimer = null;
        this._loadingOlder = false;

        // Scroll anchoring would move the view by the height of what is
        // prepended, and so would the correction in older(): one of them has to
        // go, and this one cannot be told when it applies.
        this.scrollerTarget.style.overflowAnchor = "none";

        this._takeCursor(this.element);
        this._toBottom();
        this._watchList();

        // Layout settles a moment after connect (fonts, the pane being shown),
        // and the pane's own width decides which texts overflow.
        this._observer = new ResizeObserver(() => this._measureAll());
        this._observer.observe(this.scrollerTarget);
    }

    disconnect() {
        this._observer?.disconnect();
        this._observer = null;
        this._listObserver?.disconnect();
        this._listObserver = null;
        this._unmarkPerson();
        clearTimeout(this._flashTimer);
    }

    textTargetConnected(text) {
        this._measure(text);
    }

    // ── The open person in the list ──────────────────────────────────────────

    /**
     * Marks this chat's person in the list and clears the others, and keeps
     * it so.
     *
     * The list's own selection (mail--mail-pane#_markSelected) finds the open
     * row by the PATH of its link, and every person's link has the same path
     * (/mail/fork/chat, the person is in the query), so it can neither mark the
     * right row nor leave ours alone: it clears every `data-selected` on each
     * refresh and on each open. The list is therefore watched, and the mark
     * put back whenever it is gone. Only `data-selected` and the childList
     * are observed, and the check changes nothing when the mark is right, so
     * it cannot feed itself.
     */
    _watchList() {
        const list = document.querySelector('[data-mail--mail-pane-target="list"]');

        if (null === list) {
            return;
        }

        this._markPerson();
        this._listObserver = new MutationObserver(() => this._markPerson());
        this._listObserver.observe(list, { childList: true, subtree: true, attributes: true, attributeFilter: ["data-selected"] });
    }

    _people() {
        return [...document.querySelectorAll("[data-fork-chat-person]")];
    }

    _markPerson() {
        const address = this.element.dataset.forkChat;

        this._people().forEach((row) => {
            const mine = row.dataset.forkChatPerson === address;

            if (mine === ("true" === row.dataset.selected)) {
                return;
            }

            if (mine) {
                row.dataset.selected = "true";
                row.setAttribute("aria-current", "true");
            } else {
                delete row.dataset.selected;
                row.removeAttribute("aria-current");
            }
        });
    }

    /** The chat is closing: its row stops being the open one, unless another chat has taken it. */
    _unmarkPerson() {
        const address = this.element.dataset.forkChat;

        this._people().forEach((row) => {
            if (row.dataset.forkChatPerson === address && true !== this._otherChatOpen(address)) {
                delete row.dataset.selected;
                row.removeAttribute("aria-current");
            }
        });
    }

    _otherChatOpen(address) {
        return [...document.querySelectorAll("[data-fork-chat]")].some((el) => el !== this.element && el.isConnected && el.dataset.forkChat === address);
    }

    // ── Jump to a bubble ─────────────────────────────────────────────────────

    jump(event) {
        event.preventDefault();

        const id = event.params.id;
        const bubble = this.element.querySelector(`#fork_chat_bubble_${CSS.escape(String(id))}`);

        if (null === bubble) {
            return;
        }

        const reduced = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
        const scroller = this.scrollerTarget;
        const box = bubble.getBoundingClientRect();
        const view = scroller.getBoundingClientRect();
        // Roughly a third down, so the bubble is not hard against the top edge.
        const top = scroller.scrollTop + (box.top - view.top) - view.height / 3;

        scroller.scrollTo({ top: Math.max(0, top), behavior: reduced ? "auto" : "smooth" });
        this._flash(bubble);
    }

    _flash(bubble) {
        const surface = bubble.querySelector("[data-fork-chat-surface]") ?? bubble;
        const classes = this.flashClassValue.split(/\s+/).filter(Boolean);

        // A second jump to the same bubble starts the flash over.
        clearTimeout(this._flashTimer);
        this.element.querySelectorAll("[data-fork-chat-flashing]").forEach((el) => {
            el.classList.remove(...classes);
            el.removeAttribute("data-fork-chat-flashing");
        });

        surface.classList.add(...classes);
        surface.setAttribute("data-fork-chat-flashing", "");

        this._flashTimer = setTimeout(() => {
            surface.classList.remove(...classes);
            surface.removeAttribute("data-fork-chat-flashing");
        }, 1400);
    }

    // ── Long texts ───────────────────────────────────────────────────────────

    toggleText(event) {
        const button = event.currentTarget;
        const text = button.parentElement.querySelector("[data-fork-chat-text]");

        if (null === text) {
            return;
        }

        const clamp = this.clampClassValue;
        const open = text.classList.contains(clamp);

        text.classList.toggle(clamp, !open);
        text.toggleAttribute("data-fork-chat-open", open);
        button.setAttribute("aria-expanded", String(open));
        button.textContent = open ? this.labelsValue.less : this.labelsValue.more;
    }

    _measureAll() {
        this.textTargets.forEach((text) => this._measure(text));
    }

    _measure(text) {
        const button = text.parentElement?.querySelector("[data-fork-chat-more]");

        if (!button) {
            return;
        }

        // An opened text always keeps its button: it is the way back.
        if (text.hasAttribute("data-fork-chat-open")) {
            button.classList.remove("hidden");

            return;
        }

        // Only measurable while clamped; a pane that is not shown measures 0
        // and says nothing, which the observer corrects when it is.
        if (0 === text.clientHeight) {
            return;
        }

        button.classList.toggle("hidden", text.scrollHeight <= text.clientHeight + 1);
    }

    // ── Older mail ───────────────────────────────────────────────────────────

    async older(event) {
        event?.preventDefault();

        const button = this.olderTarget;
        const before = button.dataset.before ?? "";

        if (this._loadingOlder || "" === before) {
            return;
        }

        this._loadingOlder = true;
        button.disabled = true;
        button.textContent = this.labelsValue.olderLoading;

        try {
            const url = new URL(this.olderUrlValue, window.location.origin);
            url.searchParams.set("before", before);

            const response = await fetch(url, {
                headers: { "X-Requested-With": "XMLHttpRequest", Accept: "text/html" },
                credentials: "same-origin",
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            const holder = document.createElement("template");
            holder.innerHTML = await response.text();
            const fragment = holder.content;

            const next = this._takeCursor(fragment);

            const scroller = this.scrollerTarget;
            const heightBefore = scroller.scrollHeight;
            const topBefore = scroller.scrollTop;

            // Everything that changes the height above the reader is done
            // between the two measurements, the button's row too: it goes with
            // the last page, and hidden after the correction it would push the
            // view up by its own height.
            button.disabled = false;
            button.textContent = this.labelsValue.older;
            this._setCursor(next);
            this._dropSeam(fragment);
            this.itemsTarget.prepend(fragment);

            // What was in view stays where it was: the scroll position grows by
            // exactly the height that arrived above it (less the repeated day
            // pill and subject line the seam dropped).
            scroller.scrollTop = topBefore + (scroller.scrollHeight - heightBefore);
        } catch {
            button.disabled = false;
            button.textContent = this.labelsValue.failed;
        } finally {
            this._loadingOlder = false;
        }
    }

    /**
     * Every page starts with its own day pill and subject line. Where the page
     * above ends on the same day (or under the same subject) the newer page's
     * opening one is a repeat, and goes. Compared by the keys the server
     * rendered (data-fork-chat-day, -subject) and not by the browser's clock,
     * whose timezone is not the one the days were cut in.
     */
    _dropSeam(fragment) {
        const days = fragment.querySelectorAll("[data-fork-chat-day]");
        const subjects = fragment.querySelectorAll("[data-fork-chat-subject]");
        const lastDay = days.item(days.length - 1)?.getAttribute("data-fork-chat-day");
        const lastSubject = subjects.item(subjects.length - 1)?.getAttribute("data-fork-chat-subject");
        const items = this.itemsTarget;

        let next = items.firstElementChild;

        if (null !== next && next.hasAttribute("data-fork-chat-day") && next.getAttribute("data-fork-chat-day") === lastDay) {
            next.remove();
            next = items.firstElementChild;
        }

        if (null !== next && next.hasAttribute("data-fork-chat-subject") && next.getAttribute("data-fork-chat-subject") === lastSubject) {
            next.remove();
        }
    }

    /**
     * Reads the cursor an items fragment starts with and removes it, so that
     * only one is ever in the page and the button is the single source of the
     * next `before`. Returns null when there is no cursor in what was given.
     */
    _takeCursor(root) {
        const marker = root.querySelector("[data-fork-chat-cursor]");

        if (null === marker) {
            return null;
        }

        const before = marker.dataset.before ?? "";
        marker.remove();

        // The first page's is the one the button was rendered with; only a
        // fetched page changes it.
        return root === this.element ? null : before;
    }

    _setCursor(before) {
        if (null === before) {
            return;
        }

        this.olderTarget.dataset.before = before;
        this.olderRowTarget.classList.toggle("hidden", "" === before);
    }

    // ── Mark as read ─────────────────────────────────────────────────────────

    /**
     * Marks the whole chat read by fetch. Without JS the form posts and the
     * server answers with a redirect to the chat. On 204 the dots go, the
     * button goes, and the people list is asked to refresh so the badge goes.
     */
    async markRead(event) {
        event.preventDefault();

        const form = event.currentTarget;
        const button = form.querySelector("button");

        button.disabled = true;

        try {
            const response = await fetch(form.action, {
                method: "POST",
                body: new FormData(form),
                headers: { "X-Requested-With": "fetch" },
                credentials: "same-origin",
            });

            if (204 !== response.status) {
                throw new Error(String(response.status));
            }

            this.element.querySelectorAll("[data-fork-chat-unread-dot]").forEach((dot) => dot.remove());
            this.element.querySelectorAll('[data-fork-chat-bubble][data-unread="true"]').forEach((bubble) => {
                bubble.dataset.unread = "false";
            });
            form.remove();
            this._refreshPeople();
        } catch {
            button.disabled = false;
            button.title = this.labelsValue.failed;
            button.querySelector(".action-btn-label")?.replaceChildren(this.labelsValue.failed);
        }
    }

    /** Asks the list for a refresh the way the other controllers do: through mail--mail-pane. */
    _refreshPeople() {
        const element = document.querySelector('[data-controller~="mail--mail-pane"]');

        if (null === element) {
            return;
        }

        this.application.getControllerForElementAndIdentifier(element, "mail--mail-pane")?.refreshNow();
    }

    // ── The whole mail ───────────────────────────────────────────────────────

    async toggleFull(event) {
        const button = event.currentTarget;
        const row = button.closest("[data-fork-chat-bubble]");
        const region = row?.querySelector("[data-fork-chat-full]");

        if (!region) {
            return;
        }

        const show = region.classList.contains("hidden");

        region.classList.toggle("hidden", !show);
        button.setAttribute("aria-expanded", String(show));
        button.textContent = show ? this.labelsValue.hideWhole : this.labelsValue.whole;

        if (!show || "loaded" === region.dataset.state || "loading" === region.dataset.state) {
            return;
        }

        region.dataset.state = "loading";
        region.innerHTML = "";
        const status = document.createElement("p");
        status.className = "text-xs text-ink-faint py-2";
        status.textContent = this.labelsValue.loading;
        region.append(status);

        try {
            const response = await fetch(region.dataset.url, {
                headers: { "X-Requested-With": "fetch", Accept: "text/html" },
                credentials: "same-origin",
            });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            // Visible before the mail is put in: its frame measures its own
            // height on load, and a frame laid out inside a hidden region
            // measures nothing.
            region.innerHTML = await response.text();
            region.dataset.state = "loaded";
        } catch {
            status.textContent = this.labelsValue.failed;
            delete region.dataset.state;
        }
    }

    // ── Position ─────────────────────────────────────────────────────────────

    _toBottom() {
        const scroller = this.scrollerTarget;

        scroller.scrollTop = scroller.scrollHeight;

        // The bodies of the first bubbles measure themselves a frame later; keep
        // the end in view across that, but not once the reader has moved.
        requestAnimationFrame(() => {
            if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 400) {
                scroller.scrollTop = scroller.scrollHeight;
            }
        });
    }
}
