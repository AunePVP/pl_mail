import { expect, type Locator, type Page } from "@playwright/test";
import { test } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";
import { only, row, useWorkspace } from "./support/workspace";

/**
 * FORK (FORK.md 39): the chat view — one person's mail as bubbles.
 *
 * The server's half (who counts as a person, which mail is in a chat, what a
 * bubble says) is pinned in ForkChatTimelineTest, ForkChatTextExtractorTest and
 * ForkChatTest. What only a browser can show is the page: that own mail sits
 * right and theirs left, that the quote and the signature are really gone from
 * the bubble, that a strip jumps to the right bubble, that "Älter" prepends
 * without moving the view and without a second day pill, and that the open
 * person is marked in the list.
 *
 * The real pages against app:test:seed-fork-chat (see that command for what is
 * in it); nothing is stubbed. The seed runs after seed-mail, which wipes every
 * thread of the account. The words on the page depend on the user's language,
 * so everything is found by the data- hooks of the templates, not by label.
 */

const A = "anna@example.test";
const B = "bernd@example.test";
const C = "clara@example.test";

const PERSON = (address: string) => `[data-fork-chat-person="${address}"]`;
const BUBBLE = "[data-fork-chat-bubble]";

test.beforeEach(() => {
    seed("seed-mail", "seed-fork-chat");
});

/** The bubble whose own text contains `text` (not a reference strip or a whole mail). */
function bubbleWith(page: Page, text: string): Locator {
    return page.locator(BUBBLE).filter({ has: page.locator("[data-fork-chat-text]", { hasText: text }) });
}

async function openChat(page: Page, address: string): Promise<void> {
    await page.goto(`/mail/fork/chat?with=${address}`);
    await expect(page.locator(BUBBLE).last()).toBeVisible();
}

async function atBottom(page: Page): Promise<boolean> {
    return page.evaluate(() => {
        const scroller = document.querySelector('[data-fork--chat-target="scroller"]') as HTMLElement;

        return scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 4;
    });
}

test.describe("the people list", () => {
    test("the sidebar entry opens it; people in order with preview, unread badges, and no machines", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/inbox");
        await page.locator('a[href="/mail/fork/chats"]:visible').first().click();
        await expect(page).toHaveURL(/\/mail\/fork\/chats$/);

        const addresses = await page.locator("[data-fork-chat-person]").evaluateAll((rows) =>
            rows.map((row) => (row as HTMLElement).dataset.forkChatPerson ?? ""),
        );

        // Newest mail first: A (10 minutes ago), C (30), B (four days).
        expect(addresses.filter((a) => [A, B, C].includes(a))).toEqual([A, C, B]);

        // Not people: a machine, promotions, the bin, a draft.
        for (const hidden of ["noreply@example.test", "dora@example.test", "emil@example.test", "frieda@example.test"]) {
            expect(addresses).not.toContain(hidden);
        }

        await expect(page.locator(PERSON(A))).toContainText("Anna Beispiel");
        await expect(page.locator(PERSON(A))).toContainText("Alles klar, ich melde mich morgen");
        await expect(page.locator(`${PERSON(A)} [data-fork-chat-unread]`)).toHaveText("1");
        await expect(page.locator(`${PERSON(C)} [data-fork-chat-unread]`)).toHaveText("1");
        await expect(page.locator(`${PERSON(B)} [data-fork-chat-unread]`)).toHaveCount(0);

        // B's last mail is the user's own: the preview says so.
        await expect(page.locator(PERSON(B))).toContainText(/(You|Du): Nachricht Nr\. 45 von 45/);
    });

    test("the search narrows the list", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/fork/chats");

        const box = page.locator("[data-fork-chat-search] input[name=q]");
        await box.fill("bernd");
        await box.press("Enter");

        await expect(page).toHaveURL(/q=bernd/);
        await expect(page.locator("[data-fork-chat-person]")).toHaveCount(1);
        await expect(page.locator(PERSON(B))).toBeVisible();

        await page.goto("/mail/fork/chats?q=zzzz-nobody");
        await expect(page.locator("[data-fork-chat-person]")).toHaveCount(0);
        await expect(page.locator("[data-fork-chat-empty]")).toBeVisible();
    });

    test("opening the chat marks the person, and a refresh of the list keeps the mark", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        // A chat opened by its address has the list beside it, so the rows can be clicked.
        await openChat(page, A);

        const marked = () => page.locator("[data-fork-chat-person][data-selected]").evaluateAll((rows) =>
            rows.map((row) => (row as HTMLElement).dataset.forkChatPerson),
        );
        const refresh = async () => {
            const done = page.waitForResponse((r) => r.request().headers()["x-list-fragment"] !== undefined);
            // "A job finished": the refresh that skips the 15 s floor between two.
            await page.evaluate(() =>
                document.querySelector('[data-mail--mail-pane-target="list"]')!.dispatchEvent(
                    new CustomEvent("core--mercure:jobs-changed", { bubbles: true, detail: { state: "done" } }),
                ),
            );
            await done;
            await page.waitForTimeout(300);
        };

        await expect.poll(marked).toEqual([A]);
        await refresh();
        await expect.poll(marked).toEqual([A]);

        // Another person, by a click: the chat changes and the mark moves.
        await page.locator(`${PERSON(C)} > a`).click();
        await expect(page.locator(BUBBLE).filter({ hasText: "Rechnung schon angekommen" })).toBeVisible();
        await expect(page).toHaveURL(new RegExp(`with=${C}`));
        await expect.poll(marked).toEqual([C]);
        await refresh();
        await expect.poll(marked).toEqual([C]);

        // A search box that is being typed in survives the refresh whole.
        const box = page.locator("[data-fork-chat-search] input[name=q]");
        await box.fill("typing");
        await refresh();
        await expect(box).toHaveValue("typing");
    });
});

test.describe("a chat", () => {
    test("a direct load shows the list and the chat, scrolled to the newest bubble", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        await expect(page.locator(PERSON(A))).toHaveAttribute("data-selected", "true");
        await expect(page.locator("[data-fork-chat-name]")).toHaveText("Anna Beispiel");
        await expect(page.locator(BUBBLE).last()).toBeInViewport();
        await expect.poll(() => atBottom(page)).toBe(true);

        // Day pills and both subjects.
        expect(await page.locator("[data-fork-chat-day]").count()).toBeGreaterThanOrEqual(3);
        await expect(page.locator("[data-fork-chat-subject]").filter({ hasText: "Baubesprechung Musterstadt" })).toHaveCount(1);
        // Twice, by design: the subject line comes back after the forward in between.
        expect(await page.locator("[data-fork-chat-subject]").filter({ hasText: "Angebot Dachsanierung" }).count()).toBeGreaterThanOrEqual(1);
    });

    test("own mail on the right, theirs on the left, also the own mail from another address", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const own = page.locator(`${BUBBLE}[data-own="true"] [data-fork-chat-surface]`);
        const theirs = page.locator(`${BUBBLE}[data-own="false"] [data-fork-chat-surface]`);

        // Own: the Gmail, Outlook and plain-text replies (the one from buero@ has its own test).
        await expect(own.first()).toBeVisible();
        expect(await own.count()).toBeGreaterThanOrEqual(3);
        await expect(theirs).toHaveCount(10);

        const ownLeft = await own.evaluateAll((els) => Math.min(...els.map((el) => el.getBoundingClientRect().right)));
        const theirsRight = await theirs.evaluateAll((els) => Math.min(...els.map((el) => el.getBoundingClientRect().left)));
        const pane = await page.locator('[data-fork--chat-target="scroller"]').evaluate((el) => el.getBoundingClientRect());

        // Right edge of every own bubble is near the pane's right, left edge of every theirs near its left.
        const ownRights = await own.evaluateAll((els) => els.map((el) => el.getBoundingClientRect().right));
        const theirLefts = await theirs.evaluateAll((els) => els.map((el) => el.getBoundingClientRect().left));
        for (const right of ownRights) {
            expect(pane.right - right).toBeLessThan(60);
        }
        for (const left of theirLefts) {
            expect(left - pane.left).toBeLessThan(60);
        }
        expect(ownLeft).toBeGreaterThan(0);
        expect(theirsRight).toBeGreaterThan(0);
    });

    test("Sent mail from an address that is not the account's, once it is used often enough, is own and no person", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        // Five Sent mails from buero@: all in the chat, all drawn as own.
        for (const text of ["Anfrage erhalten", "Statiker hat den Termin", "Aufmaß liegt jetzt", "Bauzeitenplan habe ich", "Der Plan ist angekommen"]) {
            const bubble = bubbleWith(page, text);
            await expect(bubble, text).toHaveCount(1);
            await expect(bubble, text).toHaveAttribute("data-own", "true");
        }

        // An address the user writes with is not somebody to chat with.
        await page.goto("/mail/fork/chats");
        await expect(page.locator(PERSON(A))).toBeVisible();
        await expect(page.locator(PERSON("buero@example.test"))).toHaveCount(0);
    });

    test("the quoted original and the signature are not in the bubble", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const text = (needle: string) => bubbleWith(page, needle).locator("[data-fork-chat-text]");

        // HTML with a closing phrase and a long signature with a logo.
        await expect(text("Terminvorschlag")).toBeVisible();
        for (const gone of ["Mit freundlichen", "Beispiel Ingenieure", "Musterstraße", "Geschäftsführer", "vertrauliche"]) {
            await expect(text("Terminvorschlag")).not.toContainText(gone);
        }

        // Own reply, Gmail style.
        await expect(text("Donnerstag 10 Uhr passt")).not.toContainText("Terminvorschlag");
        await expect(text("Donnerstag 10 Uhr passt")).not.toContainText("schrieb");

        // Open-Xchange: attribution inside the blockquote, then a signature.
        await expect(text("Der Schlüssel liegt beim Hausmeister")).not.toContainText("hat am");
        await expect(text("Der Schlüssel liegt beim Hausmeister")).not.toContainText("Donnerstag 10 Uhr passt");
        await expect(text("Der Schlüssel liegt beim Hausmeister")).not.toContainText("Musterstraße");

        // Outlook: a header block, no blockquote.
        await expect(text("Danke, dann sehen wir uns")).not.toContainText("Gesendet");
        await expect(text("Danke, dann sehen wir uns")).not.toContainText("Betreff");
        await expect(text("Danke, dann sehen wir uns")).not.toContainText("Hausmeister");

        // Plain text, quoted with ">" lines.
        await expect(text("das Angebot bekommen Sie morgen")).not.toContainText("Quadratmeter");
        await expect(text("das Angebot bekommen Sie morgen")).not.toContainText(">");
        // The plain-text mail itself keeps its words.
        await expect(text("180 Quadratmeter")).toContainText("Dachsanierung");
    });

    test("reference strips: none above the answered mail, a jump, an opening, a quote", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        // Answers to the mail right above: no strip.
        for (const needle of ["Donnerstag 10 Uhr passt", "Der Schlüssel liegt beim Hausmeister", "Danke, dann sehen wir uns", "das Angebot bekommen Sie morgen"]) {
            await expect(bubbleWith(page, needle).locator("[data-fork-chat-reference]")).toHaveCount(0);
        }

        // A mail that answers none: no strip.
        await expect(bubbleWith(page, "Punkte vom Aufmaß").locator("[data-fork-chat-reference]")).toHaveCount(0);

        // The answer to the very first mail: a jump.
        const answer = bubbleWith(page, "Kommt der Statiker auch mit");
        const jump = answer.locator('[data-fork-chat-reference="jump"]');
        await expect(jump).toContainText("Terminvorschlag");

        const target = bubbleWith(page, "Terminvorschlag");
        await jump.click();
        await expect(target.locator("[data-fork-chat-surface]")).toHaveAttribute("data-fork-chat-flashing", "");
        await expect(target).toBeInViewport();
        // The flash goes again.
        await expect(target.locator("[data-fork-chat-surface]")).not.toHaveAttribute("data-fork-chat-flashing", "", { timeout: 4000 });

        // It answers the user's own mail: the strip names "Du" (or "You"), not the account.
        const own = bubbleWith(page, "Alles klar, ich melde mich").locator('[data-fork-chat-reference="jump"]');
        await expect(own).toContainText(/^\s*(Du|You)\b/);
        await expect(own).not.toContainText("Büro Beispiel");

        // The answer to a mail of another chat: a link that opens it.
        const open = bubbleWith(page, "Kannst du Clara bitte").locator('[data-fork-chat-reference="open"]');
        await expect(open).toHaveAttribute("href", /\/mail\/message\/\d+/);
        await expect(open).toContainText("Rechnung schon angekommen");

        // The answer to a mail the mailbox does not hold: read from the quote.
        const quote = bubbleWith(page, "Abnahme steht jetzt fest").locator('[data-fork-chat-reference="quote"]');
        await expect(quote).toContainText("Welcher Tag passt Ihnen");
    });

    test("Mehr and Weniger only on the long mail; a table gets its hint; a forward its card", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const more = page.locator("[data-fork-chat-more]:not(.hidden)");
        await expect(more).toHaveCount(1);

        const long = bubbleWith(page, "Punkt 1 der Liste");
        const text = long.locator("[data-fork-chat-text]");
        await long.scrollIntoViewIfNeeded();
        const clamped = (await text.boundingBox())!.height;

        await long.locator("[data-fork-chat-more]").click();
        await expect(text).toHaveAttribute("data-fork-chat-open", "");
        expect((await text.boundingBox())!.height).toBeGreaterThan(clamped + 20);
        await long.locator("[data-fork-chat-more]").click();
        await expect(text).not.toHaveAttribute("data-fork-chat-open", "");
        expect((await text.boundingBox())!.height).toBeLessThan(clamped + 2);

        await expect(page.locator('[data-fork-chat-hint="rich"]')).toHaveCount(1);
        await expect(bubbleWith(page, "Dachlatten").locator('[data-fork-chat-hint="rich"]')).toBeVisible();

        // The forward without a comment: a card with what the sender added, and its PDF.
        const forward = page.locator(BUBBLE).filter({ has: page.locator("[data-fork-chat-card]", { hasText: "Hallo Anna, im Anhang" }) });
        await expect(forward).toHaveCount(1);
        await expect(forward.locator("[data-fork-chat-text]")).toHaveCount(0);
        await expect(forward.locator("[data-fork-chat-attachments]")).toContainText("bauzeitenplan.pdf");
    });

    test("the whole mail loads under its bubble, closes and opens again", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const bubble = bubbleWith(page, "Kommt der Statiker auch mit");
        const toggle = bubble.locator("[data-fork-chat-full-toggle]");
        const body = bubble.locator("[data-fork-chat-full-body]");
        let requests = 0;
        page.on("request", (r) => {
            if (r.url().includes("/mail/fork/chat/message/")) {
                requests++;
            }
        });

        await toggle.click();
        await expect(body).toBeVisible();
        await expect(body).toContainText("Angebot Dachsanierung");

        // The mail itself, in its sandboxed frame, measured to its height.
        const frame = body.locator("iframe").first();
        await expect(frame).toBeVisible();
        await expect.poll(async () => (await frame.boundingBox())?.height ?? 0).toBeGreaterThan(30);
        await expect(page.frameLocator(`#${await bubble.getAttribute("id")} iframe`).first().locator("body")).toContainText("Kommt der Statiker auch mit");

        await toggle.click();
        await expect(body).toBeHidden();
        await toggle.click();
        await expect(body).toBeVisible();
        expect(requests).toBe(1);
    });

    test("older mail is prepended, the view stays, no day or subject is shown twice", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, B);

        await expect(page.locator(BUBBLE)).toHaveCount(40);
        await expect(page.locator("[data-fork-chat-day]")).toHaveCount(1);
        await expect(page.locator("[data-fork-chat-subject]")).toHaveCount(1);

        const scroller = page.locator('[data-fork--chat-target="scroller"]');
        const older = page.locator('[data-fork--chat-target="older"]');
        await scroller.evaluate((el) => (el.scrollTop = 0));
        await expect(older).toBeVisible();

        // The first bubble of the page and where it stands inside the pane.
        const first = bubbleWith(page, "Nachricht Nr. 6 von");
        const standing = async () => (await first.boundingBox())!.y - (await scroller.boundingBox())!.y;
        const before = await standing();

        await older.click();
        await expect(page.locator(BUBBLE)).toHaveCount(45);
        expect(Math.abs((await standing()) - before)).toBeLessThan(3);

        // The five older mails are the same day and subject as the page below
        // them: still one pill and one line, and nothing left to ask for.
        await expect(page.locator("[data-fork-chat-day]")).toHaveCount(1);
        await expect(page.locator("[data-fork-chat-subject]")).toHaveCount(1);
        await expect(page.locator('[data-fork--chat-target="olderRow"]')).toBeHidden();
        await expect(page.locator(BUBBLE).first()).toContainText("Nachricht Nr. 1 von");
    });

    test("the chat button in a conversation opens the chat with that person", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        await page.locator("[data-fork-chat-reply] a").click();
        const button = page.locator(`a[href="/mail/fork/chat?with=${A}"]`).first();
        await expect(button).toBeVisible();
        await button.click();

        await expect(page.locator("[data-fork-chat-name]")).toHaveText("Anna Beispiel");
        await expect(page.locator(BUBBLE).last()).toBeVisible();
    });

    test("Back from the answer to the last mail returns to the people list", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/fork/chats");
        await page.locator(`${PERSON(A)} > a`).click();
        await expect(page.locator(BUBBLE).last()).toBeVisible();

        await page.locator("[data-fork-chat-reply] a").click();
        await expect(page.locator("[data-thread-subject], h1").first()).toBeVisible();
        await expect(page.locator(BUBBLE)).toHaveCount(0);

        await page.locator('[data-action~="click->mail--mail-pane#close"]').first().click();
        await expect(page).toHaveURL(/\/mail\/fork\/chat/);
        await expect(page.locator(PERSON(A))).toBeVisible();
    });

    test("a phone shows the list, then the chat, and nothing overflows", async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto("/mail/fork/chats");
        await page.locator(`${PERSON(A)} > a`).click();
        await expect(page.locator(BUBBLE).last()).toBeVisible();

        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(0);

        const wide = await page.locator("[data-fork-chat-surface]").evaluateAll((els) =>
            els.filter((el) => el.getBoundingClientRect().right > window.innerWidth + 1).length,
        );
        expect(wide).toBe(0);
    });
});

test.describe("what it does not do", () => {
    test("people that are none answer 404, as does an invalid address", async ({ page }) => {
        for (const address of ["dora@example.test", "emil@example.test", "frieda@example.test", "nobody@example.test", "not-an-address", ""]) {
            const response = await page.goto(`/mail/fork/chat?with=${encodeURIComponent(address)}`);
            expect(response?.status(), address).toBe(404);
        }
    });

    test("opening a chat leaves the unread counts as they were", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/fork/chats");
        const counts = () => page.locator(`${PERSON(A)} [data-fork-chat-unread], ${PERSON(C)} [data-fork-chat-unread]`).allTextContents();
        expect(await counts()).toEqual(["1", "1"]);

        await page.locator(`${PERSON(A)} > a`).click();
        await expect(page.locator(BUBBLE).last()).toBeVisible();
        await expect(bubbleWith(page, "Alles klar").locator("[data-fork-chat-unread-dot]")).toBeVisible();
        await page.waitForTimeout(1500);

        await page.goto("/mail/fork/chats");
        expect(await counts()).toEqual(["1", "1"]);
        await page.goto(`/mail/fork/chat?with=${A}`);
        await expect(bubbleWith(page, "Alles klar").locator("[data-fork-chat-unread-dot]")).toBeVisible();
    });
});

/**
 * The chat view as a setting: Mails | Chats at the top of the Inbox and of the
 * chat list; with it on, the Inbox IS the chat list.
 *
 * The setting is the user's, and every spec of this worker signs in as the
 * same user, so it is put back to "Mails" before and after each test here,
 * also after a failure: a redirecting Inbox would break every other file.
 */
test.describe("the chat view as a setting", () => {
    const SWITCH = "[data-fork-chat-switch]";
    const SIDE = (side: "mails" | "chats") => `${SWITCH} [data-fork-chat-switch-side="${side}"]`;

    async function mailsOn(page: Page): Promise<void> {
        await page.goto("/mail/fork/chats");

        if ("true" === (await page.locator(SIDE("chats")).getAttribute("aria-pressed"))) {
            await page.locator(SIDE("mails")).click();
            await expect(page).toHaveURL(/\/mail\/inbox/);
        }
    }

    test.beforeEach(async ({ page }) => {
        await mailsOn(page);
    });

    test.afterEach(async ({ page }) => {
        await mailsOn(page);
        await useWorkspace(page, only("list"));
    });

    test("the switch is on the Inbox, Chats leads to the chat list and the Inbox follows", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/inbox");

        await expect(page.locator(SWITCH)).toBeVisible();
        await expect(page.locator(SIDE("mails"))).toHaveAttribute("aria-pressed", "true");
        await expect(page.locator(SIDE("chats"))).toHaveAttribute("aria-pressed", "false");

        await page.locator(SIDE("chats")).click();
        await expect(page).toHaveURL(/\/mail\/fork\/chats$/);
        await expect(page.locator(PERSON(A))).toBeVisible();
        await expect(page.locator(SIDE("chats"))).toHaveAttribute("aria-pressed", "true");
        await expect(page.locator(SIDE("mails"))).toHaveAttribute("aria-pressed", "false");

        // The Inbox is the chat list now, also by its own address.
        await page.goto("/mail/inbox");
        await expect(page).toHaveURL(/\/mail\/fork\/chats$/);
        await expect(page.locator(PERSON(A))).toBeVisible();

        // Other lists stay lists of mail.
        await page.goto("/mail/starred");
        await expect(page).toHaveURL(/\/mail\/starred/);
        await expect(page.locator("[data-fork-chat-person]")).toHaveCount(0);
        await expect(page.locator(SWITCH)).toHaveCount(0);
    });

    test("the list's refresh keeps the people and the switch while the setting is on", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/inbox");
        await page.locator(SIDE("chats")).click();
        await expect(page.locator(PERSON(A))).toBeVisible();

        const done = page.waitForResponse((r) => r.request().headers()["x-list-fragment"] !== undefined);
        await page.evaluate(() =>
            document.querySelector('[data-mail--mail-pane-target="list"]')!.dispatchEvent(
                new CustomEvent("core--mercure:jobs-changed", { bubbles: true, detail: { state: "done" } }),
            ),
        );
        await done;
        await page.waitForTimeout(300);

        await expect(page.locator(PERSON(A))).toBeVisible();
        await expect(page.locator(PERSON(B))).toBeVisible();
        await expect(page.locator(SIDE("chats"))).toHaveAttribute("aria-pressed", "true");

        // A list poll that still asks for the Inbox is answered with the chat list.
        const poll = await page.request.get("/mail/inbox", { headers: { "X-List-Fragment": "inbox-list-frame" } });
        expect(await poll.text()).toContain("data-fork-chat-person");
    });

    test("Mails brings the Inbox back, also after a reload", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto("/mail/inbox");
        await page.locator(SIDE("chats")).click();
        await expect(page).toHaveURL(/\/mail\/fork\/chats$/);

        await page.locator(SIDE("mails")).click();
        await expect(page).toHaveURL(/\/mail\/inbox/);
        await expect(page.locator("[data-fork-chat-person]")).toHaveCount(0);
        await expect(page.locator('a[href^="/mail/thread/"]').first()).toBeVisible();

        await page.reload();
        await expect(page).toHaveURL(/\/mail\/inbox/);
        await expect(page.locator(SIDE("mails"))).toHaveAttribute("aria-pressed", "true");
    });

    test("the switch fits a phone and does not wrap", async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto("/mail/inbox");
        await expect(page.locator(SWITCH)).toBeVisible();

        const box = await page.locator(`${SWITCH} [role=group]`).boundingBox();
        expect(box!.height).toBeLessThan(40);
        expect(box!.x + box!.width).toBeLessThanOrEqual(390);

        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(0);
    });

    test("Alles als gelesen markieren clears the dots and the badge, and it stays read", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const button = page.locator("[data-fork-chat-mark-read]");
        await expect(button).toBeVisible();
        await expect(page.locator("[data-fork-chat-unread-dot]")).toHaveCount(1);
        await expect(page.locator(`${PERSON(A)} [data-fork-chat-unread]`)).toHaveText("1");

        await button.click();

        await expect(page.locator("[data-fork-chat-unread-dot]")).toHaveCount(0);
        await expect(page.locator(`${BUBBLE}[data-unread="true"]`)).toHaveCount(0);
        await expect(button).toHaveCount(0);
        // The people list follows: the badge goes without a reload.
        await expect(page.locator(`${PERSON(A)} [data-fork-chat-unread]`)).toHaveCount(0);

        // Read for good: after a reload, and in the normal view of the conversation.
        await page.reload();
        await expect(page.locator(BUBBLE).last()).toBeVisible();
        await expect(page.locator("[data-fork-chat-unread-dot]")).toHaveCount(0);
        await expect(page.locator("[data-fork-chat-mark-read]")).toHaveCount(0);
        await expect(page.locator(`${PERSON(A)} [data-fork-chat-unread]`)).toHaveCount(0);
        // Clara's mail is untouched.
        await expect(page.locator(`${PERSON(C)} [data-fork-chat-unread]`)).toHaveText("1");
    });

    test("a chat with nothing unread has no such button", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, B);

        await expect(page.locator("[data-fork-chat-mark-read]")).toHaveCount(0);
    });

    // The switch is the SECOND row on purpose: the list's toolbar stays the
    // first row at exactly the pane headers' height, so one rule runs under
    // both (message-pane.spec.ts, workspaces.spec.ts hold the same for mail).
    test("the first row of the list ends where the pane header beside it ends", async ({ page }) => {
        await page.setViewportSize({ width: 1920, height: 1000 });

        // The Inbox with a Message pane beside it.
        seed("seed-mail", "seed-fork-chat");
        await useWorkspace(page, row("list", "message"));
        await page.goto("/mail/inbox");
        await mailRow(page, INBOX_SUBJECTS.read).click();
        const back = page.locator('[data-surface="reading"] [data-action="click->mail--mail-pane#close"]');
        await expect(back).toBeVisible();

        const listBar = (await page.locator("[data-toolbar-row]").locator("..").boundingBox())!;
        const readingBar = (await back.locator("xpath=../..").boundingBox())!;
        expect(Math.abs(readingBar.y + readingBar.height - (listBar.y + listBar.height))).toBeLessThan(1);

        // The switch comes after it.
        const switchBox = (await page.locator(SWITCH).boundingBox())!;
        expect(switchBox.y).toBeGreaterThanOrEqual(listBar.y + listBar.height - 1);
    });

    test("the same on the chat list with a chat open beside it", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openChat(page, A);

        const listBar = (await page.locator("[data-fork-chat-search]").boundingBox())!;
        const chatBar = (await page.locator("[data-fork-chat] > div").first().boundingBox())!;
        expect(Math.abs(chatBar.y + chatBar.height - (listBar.y + listBar.height))).toBeLessThan(1);
        expect(Math.abs(chatBar.height - listBar.height)).toBeLessThan(1);

        const switchBox = (await page.locator(SWITCH).boundingBox())!;
        expect(switchBox.y).toBeGreaterThanOrEqual(listBar.y + listBar.height - 1);
    });
});
