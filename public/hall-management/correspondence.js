(() => {
    "use strict";
    const root = document.getElementById("hall-dashboard"),
        meta = document.querySelector('meta[name="hall-letters-url"]');
    if (!root || !meta) return;
    const $ = (id) => document.getElementById(id),
        nf = new Intl.NumberFormat("fa-IR"),
        fa = (v) => String(v ?? "").replace(/[0-9]/g, (c) => "۰۱۲۳۴۵۶۷۸۹"[c]),
        clock = new Intl.DateTimeFormat("fa-IR", {
            timeZone: "Asia/Tehran",
            hour: "2-digit",
            minute: "2-digit",
            second: "2-digit",
        }),
        url = new URL(meta.content, location.href);
    if (url.origin !== location.origin) return;
    let active = false,
        page = 1,
        items = [],
        timer,
        debounce,
        controller,
        sequence = 0,
        disposed = false,
        loading = false,
        selected = null,
        historyPage = 0,
        historyController,
        historyLoading = false;
    const node = (tag, cls, text) => {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text != null) e.textContent = fa(text);
        return e;
    };
    function blank() {
        items = [];
        selected = null;
        $("letters-feed").replaceChildren();
        $("letter-flow-events").replaceChildren();
        $("letter-flow-summary").replaceChildren();
        for (const key of ["open", "pending", "overdue", "answered"])
            $("letters-" + key).textContent = "—";
        if ($("letter-flow-dialog").open) $("letter-flow-dialog").close();
    }
    async function request(target, signal) {
        const response = await fetch(target, {
            credentials: "same-origin",
            cache: "no-store",
            headers: { Accept: "application/json" },
            signal,
        });
        if ([401, 403].includes(response.status) || response.redirected) {
            blank();
            window.dispatchEvent(new Event("hall:locked"));
            disposed = true;
            location.replace(
                document.querySelector('meta[name="hall-unlock-url"]').content,
            );
            throw new Error("ورود به نمایشگر مدیریت لازم است.");
        }
        if (!response.ok)
            throw new Error("دریافت اطلاعات انجام نشد؛ دوباره تلاش کنید.");
        return response.json();
    }
    function state(text) {
        $("letters-freshness").textContent = text;
    }
    function rowCard(row) {
        const card = node(
                "article",
                "letter-card" + (row.overdue ? " is-overdue" : ""),
            ),
            top = node("div", "letter-card-top"),
            number = node("span", "letter-number", row.number || "بدون شماره"),
            tags = node("div", "letter-tags");
        tags.append(
            node("span", "letter-state state-" + row.state, row.state_label),
        );
        if (row.priority !== "normal")
            tags.append(node("span", "letter-priority", row.priority_label));
        if (row.overdue) tags.append(node("span", "letter-late", "مهلت گذشته"));
        top.append(number, tags);
        const subject = node("h3", "letter-subject", row.subject),
            sender = node("p", "letter-sender", "فرستنده: " + row.sender),
            waiting = node(
                "p",
                "letter-waiting",
                row.waiting_on.length
                    ? "منتظر اقدام: " + row.waiting_on.join("، ")
                    : "اقدام باز برای شخصی ثبت نشده است.",
            ),
            foot = node("div", "letter-card-foot"),
            activity = node("div", "letter-activity");
        activity.append(
            node("span", "", row.activity + " · " + (row.actor || "—")),
            node("time", "", row.activity_at),
        );
        const button = node("button", "letter-open", "نمایش روند");
        button.type = "button";
        button.dataset.letterId = row.id;
        button.onclick = () => openFlow(row);
        foot.append(activity, button);
        card.append(top, subject, sender, waiting);
        if (row.due_at)
            card.append(node("p", "letter-due", "مهلت: " + row.due_at));
        card.append(foot);
        return card;
    }
    function paint(data) {
        items = data.items;
        for (const key of ["open", "pending", "overdue", "answered"])
            $("letters-" + key).textContent = nf.format(data.summary[key] ?? 0);
        const focused = document.activeElement?.dataset.letterId;
        $("letters-feed").replaceChildren(
            ...(items.length
                ? items.map(rowCard)
                : [
                      node(
                          "p",
                          "letters-empty",
                          "نامه‌ای با این فیلترها پیدا نشد.",
                      ),
                  ]),
        );
        if (focused)
            $("letters-feed")
                .querySelector('[data-letter-id="' + focused + '"]')
                ?.focus({ preventScroll: true });
        $("letters-count").textContent = nf.format(data.total) + " نامه";
        $("letters-page").textContent = "صفحه " + nf.format(data.page);
        $("letters-previous").disabled = page === 1;
        $("letters-next").disabled = !data.has_more;
        state("آخرین دریافت " + clock.format(new Date(data.updated_at)));
        $("letters-error").hidden = true;
        $("connection").dataset.state = "live";
        $("connection-label").textContent = "مکاتبات · به‌روز";
    }
    async function load(reset = false) {
        if (!active || document.hidden || disposed) return;
        clearTimeout(timer);
        if (reset) page = 1;
        controller?.abort();
        controller = new AbortController();
        const current = controller,
            id = ++sequence,
            timeout = setTimeout(() => current.abort(), 10000);
        loading = true;
        $("letters-feed").setAttribute("aria-busy", "true");
        $("letters-previous").disabled = true;
        $("letters-next").disabled = true;
        state("در حال دریافت مکاتبات…");
        try {
            const target = new URL(url);
            target.search = new URLSearchParams({
                q: $("letters-search").value,
                status: $("letters-status").value,
                priority: $("letters-priority").value,
                page: String(page),
            });
            const data = await request(target, current.signal);
            if (id !== sequence || !active) return;
            paint(data);
        } catch (e) {
            if (id === sequence && active && !disposed) {
                if (
                    e.name === "AbortError" &&
                    current.signal.aborted &&
                    controller !== current
                )
                    return;
                items = [];
                $("letters-feed").replaceChildren();
                $("letters-count").textContent = "";
                $("letters-error").hidden = false;
                $("letters-error").textContent =
                    "دریافت تازه انجام نشد؛ " +
                    (e.name === "AbortError"
                        ? "اتصال را بررسی و دوباره تلاش کنید."
                        : e.message);
                state("اطلاعات به‌روز نیست");
                $("connection").dataset.state = "stale";
                $("connection-label").textContent = "دریافت مکاتبات ناموفق";
            }
        } finally {
            clearTimeout(timeout);
            if (id === sequence) {
                loading = false;
                $("letters-feed").setAttribute("aria-busy", "false");
                if (active && !document.hidden && !disposed)
                    timer = setTimeout(() => load(), 15000);
            }
        }
    }
    function selectTab(name, focus = false) {
        const next = name === "correspondence";
        if (active === next) return;
        active = next;
        root.dataset.activeTab = next ? "correspondence" : "orders";
        document.querySelectorAll("[data-hall-tab]").forEach((button) => {
            const selected = button.dataset.hallTab === name;
            button.setAttribute("aria-selected", String(selected));
            button.tabIndex = selected ? 0 : -1;
            if (selected && focus) button.focus();
        });
        $("hall-orders-panel").hidden = next;
        $("hall-letters-panel").hidden = !next;
        $("letters-rail").hidden = !next;
        root.querySelectorAll("[data-orders-only]").forEach(
            (e) => (e.hidden = next),
        );
        clearTimeout(timer);
        clearTimeout(debounce);
        controller?.abort();
        historyController?.abort();
        sequence++;
        if ($("letter-flow-dialog").open) $("letter-flow-dialog").close();
        window.dispatchEvent(
            new CustomEvent("hall:tabchange", { detail: { tab: name } }),
        );
        if (next) {
            $("connection").dataset.state = "loading";
            $("connection-label").textContent = "در حال دریافت مکاتبات";
            load();
        }
    }
    root.querySelectorAll("[data-hall-tab]").forEach((button) => {
        button.onclick = () => selectTab(button.dataset.hallTab);
        button.onkeydown = (e) => {
            if (["ArrowRight", "ArrowLeft", "Home", "End"].includes(e.key)) {
                e.preventDefault();
                selectTab(
                    e.key === "Home"
                        ? "orders"
                        : e.key === "End"
                          ? "correspondence"
                          : active
                            ? "orders"
                            : "correspondence",
                    true,
                );
            }
        };
    });
    function openFlow(row) {
        selected = row;
        historyPage = 0;
        $("letter-flow-title").textContent = fa(
            row.number + " · " + row.subject,
        );
        $("letter-flow-summary").replaceChildren(
            node("p", "", "فرستنده: " + row.sender),
            node("p", "", "وضعیت: " + row.state_label),
            node("p", "", "ارسال: " + row.sent_at),
            ...(row.due_at ? [node("p", "", "مهلت: " + row.due_at)] : []),
            node(
                "p",
                "",
                "افراد درگیر: " +
                    row.participants
                        .map((p) => p.name + " (" + p.state + ")")
                        .join("، "),
            ),
        );
        $("letter-flow-events").replaceChildren();
        $("letter-flow-dialog").showModal();
        loadHistory(false);
    }
    async function loadHistory(append) {
        if (!selected || historyLoading) return;
        historyController?.abort();
        historyController = new AbortController();
        const current = historyController,
            id = selected.id,
            next = append ? historyPage + 1 : 1,
            timeout = setTimeout(() => current.abort(), 10000);
        historyLoading = true;
        $("letter-flow-status").textContent = "در حال دریافت رویدادها…";
        $("letter-flow-more").disabled = true;
        try {
            const target = new URL(
                url.pathname + "/" + id + "/history",
                location.origin,
            );
            target.searchParams.set("page", next);
            const data = await request(target, current.signal);
            if (
                !selected ||
                selected.id !== id ||
                current !== historyController
            )
                return;
            const rows = data.items.map((event) => {
                const li = node("li", "letter-flow-event");
                li.append(
                    node("strong", "", event.action),
                    node(
                        "span",
                        "",
                        [event.actor, event.detail].filter(Boolean).join(" · "),
                    ),
                    node("time", "", event.at),
                );
                return li;
            });
            if (!append) $("letter-flow-events").replaceChildren();
            $("letter-flow-events").append(...rows);
            historyPage = next;
            $("letter-flow-more").hidden = !data.has_more;
            $("letter-flow-status").textContent = data.total
                ? nf.format(data.total) + " رویداد ثبت‌شده · جدیدترین در بالا"
                : "برای این نامه هنوز رویدادی ثبت نشده است.";
        } catch (e) {
            if (current === historyController && selected) {
                $("letter-flow-status").textContent =
                    e.name === "AbortError"
                        ? "دریافت رویدادها طول کشید؛ دوباره تلاش کنید."
                        : e.message;
                $("letter-flow-more").hidden = false;
                $("letter-flow-more").textContent = "تلاش مجدد";
            }
        } finally {
            clearTimeout(timeout);
            if (current === historyController) {
                historyLoading = false;
                $("letter-flow-more").disabled = false;
            }
        }
    }
    $("letter-flow-close").onclick = () => $("letter-flow-dialog").close();
    $("letter-flow-dialog").addEventListener("close", () => {
        selected = null;
        historyController?.abort();
        historyController = null;
        historyLoading = false;
    });
    $("letter-flow-more").onclick = () => loadHistory(historyPage > 0);
    $("letters-filters").onsubmit = (e) => {
        e.preventDefault();
        load(true);
    };
    $("letters-search").oninput = () => {
        clearTimeout(debounce);
        clearTimeout(timer);
        controller?.abort();
        sequence++;
        page = 1;
        items = [];
        $("letters-feed").replaceChildren();
        $("letters-count").textContent = "";
        $("letters-previous").disabled = true;
        $("letters-next").disabled = true;
        state("در حال جستجو…");
        debounce = setTimeout(() => load(true), 350);
    };
    for (const id of ["letters-status", "letters-priority"])
        $(id).onchange = () => load(true);
    $("letters-retry").onclick = () => load();
    $("letters-previous").onclick = () => {
        if (page > 1 && !loading) {
            page--;
            load();
        }
    };
    $("letters-next").onclick = () => {
        if (!loading) {
            page++;
            load();
        }
    };
    document.addEventListener("visibilitychange", () => {
        clearTimeout(timer);
        if (document.hidden) {
            controller?.abort();
            sequence++;
        } else if (active) load();
    });
    window.addEventListener("pagehide", () => {
        disposed = true;
        clearTimeout(timer);
        clearTimeout(debounce);
        controller?.abort();
        historyController?.abort();
        blank();
    });
    window.addEventListener("hall:locked", blank);
})();
