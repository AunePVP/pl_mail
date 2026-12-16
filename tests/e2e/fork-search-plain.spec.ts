import { test, expect } from "./support/test";
import type { Page } from "@playwright/test";
import { seed } from "./support/config";

/**
 * FORK (FORK.md 35): a plain search asks no language model.
 *
 * Enter and the magnifier run the ordinary search: the list, "Termine dazu"
 * and "Beste Treffer". The summary box that used to write itself above every
 * result list is gone from the page, and nothing asks for one. The way to an
 * answer is the "KI-Suche" button, which opens the search chat
 * (fork-search-chat.spec.ts).
 *
 * The magnifier used to be an icon nothing happened on; it is a button now.
 */
test.beforeEach(() => {
    seed("seed-mail");
});

const box = (page: Page) => page.locator('#search-shell input[name="q"]');

/** Every request for the summary or the chat while the page is open. */
function watchForModel(page: Page): string[] {
    const asked: string[] = [];

    page.on("request", (request) => {
        if (/\/mail\/search\/fork\/(answer|chat)/.test(request.url())) asked.push(request.url());
    });

    return asked;
}

test("Enter runs the ordinary search and asks no model", async ({ page }) => {
    const asked = watchForModel(page);

    await page.goto("/mail/inbox");
    await box(page).fill("e2e");
    await box(page).press("Enter");

    await expect(page).toHaveURL(/\/mail\/search\?q=e2e$/);
    await expect(page.locator("[data-fork-search-insight]")).toBeAttached();
    await expect(page.locator("turbo-frame#fork-search-answer")).toHaveCount(0);
    await expect(page.locator("[data-fork--search-chat-target]")).toHaveCount(0);

    // The panels that are there have had their turn to load by now.
    await page.waitForTimeout(800);
    expect(asked).toEqual([]);
});

test("the magnifier runs the same search", async ({ page }) => {
    const asked = watchForModel(page);

    await page.goto("/mail/inbox");
    await box(page).fill("e2e");
    await page.locator("[data-fork-search-submit]").click();

    await expect(page).toHaveURL(/\/mail\/search\?q=e2e$/);
    await expect(page.locator("turbo-frame#fork-search-answer")).toHaveCount(0);

    await page.waitForTimeout(800);
    expect(asked).toEqual([]);
});

test("the magnifier does nothing on an empty box", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.locator("[data-fork-search-submit]").click();

    await expect(page).toHaveURL(/\/mail\/inbox/);
});

/**
 * FORK (FORK.md 37): "KI-Suche" asks the whole search, the chips with what is
 * typed. It used to read only the input, and did nothing when everything was
 * a chip. `space:` stays out: the chat searches every account.
 */
test("KI-Suche asks the chips with what is typed, without space:", async ({ page }) => {
    await page.goto("/mail/inbox");
    await box(page).fill("from:anna space:Arbeit ");
    await expect(page.locator("#search-shell .search-chip")).toHaveCount(2);
    await box(page).fill("rechnung mai");

    await page.locator("[data-fork-ai-search]").click();

    await expect(page).toHaveURL(/\/mail\/search\?q=from%3Aanna(%20|\+)rechnung(%20|\+)mai&fork_ai=1$/);
});

test("KI-Suche with only chips still asks", async ({ page }) => {
    await page.goto("/mail/inbox");
    await box(page).fill("from:anna ");
    await expect(page.locator("#search-shell .search-chip")).toHaveCount(1);
    await expect(box(page)).toHaveValue("");

    await page.locator("[data-fork-ai-search]").click();

    await expect(page).toHaveURL(/\/mail\/search\?q=from%3Aanna&fork_ai=1$/);
});
