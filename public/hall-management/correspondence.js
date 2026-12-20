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
        for (const key of ["open", "pending", "overdue", "closed"])
            $("letters-" + key).textContent = "—";
        for (const id of [
            "letters-distribution",
            "letters-owners",
            "letters-attention",
            "letters-recent",
        ])
            $(id).replaceChildren();
        $("letters-total").textContent = "—";
        $("letters-donut-total").textContent = "—";
        $("letters-donut").style.background = "";
        $("letter-flow-title").textContent = "";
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
    const statusColors = {
        pending: "#dda246",
        reviewing: "#647cda",
        answered: "#26a18d",
        completed: "#558c6a",
        closed: "#9aa9be",
        sent: "#a183cc",
    };
    function showView(view) {
        const list = view === true || view === "list",
            followup = view === "followup";
        $("letters-list").hidden = !list;
        $("letters-overview").hidden = list;
        $("letters-show-list").setAttribute("aria-pressed", String(list));
        $("letters-show-overview").setAttribute(
            "aria-pressed",
            String(!list && !followup),
        );
        $("letters-show-followup").setAttribute(
            "aria-pressed",
            String(followup),
        );
        root.querySelectorAll(".distribution-panel,.owners-panel").forEach(
            (panel) => (panel.hidden = followup),
        );
        root.querySelectorAll(".attention-panel,.recent-panel").forEach(
            (panel) => (panel.hidden = !followup),
        );
    }
    function filterLetters(status = "all", owner = "", name = "") {
        $("letters-search").value = "";
        $("letters-priority").value = "";
        $("letters-status").value = status;
        $("letters-owner").value = owner;
        $("letters-owner-label").hidden = !owner;
        $("letters-owner-label").textContent = owner
            ? "مسئول اقدام: " + name
            : "";
        showView(true);
        load(true);
    }
    function emptyOverview(text) {
        return node("p", "overview-empty", text);
    }
    function compactLetter(letter, detail, badge, key) {
        const button = node("button", "overview-letter");
        button.type = "button";
        button.dataset.overviewKey = key;
        const content = node("span", "overview-letter-content");
        content.append(
            node("strong", "", letter.subject),
            node("span", "", detail),
        );
        button.append(
            content,
            node(
                "span",
                "overview-letter-badge" +
                    (key.startsWith("attention-") && letter.overdue
                        ? " is-late"
                        : ""),
                badge,
            ),
            node("span", "overview-chevron", "←"),
        );
        button.title = [
            letter.number,
            letter.subject,
            "فرستنده: " + letter.sender,
            ...letter.waiting_on,
        ].join(" · ");
        button.onclick = () => openFlow(letter);
        return button;
    }
    function paintOverview(data) {
        const overview = data.overview,
            total = data.summary.total || 0,
            focused = document.activeElement?.dataset.overviewKey;
        $("letters-total").textContent = nf.format(total);
        $("letters-donut-total").textContent = nf.format(total);
        const states = [
            "pending",
            "reviewing",
            "answered",
            "completed",
            "closed",
            "sent",
        ];
        const rows = states
            .map((state) =>
                overview.distribution.find((r) => r.state === state),
            )
            .filter(Boolean);
        let start = 0;
        const segments = rows.map((row) => {
            const end = start + (row.count / Math.max(1, total)) * 100;
            const part = `${statusColors[row.state]} ${start}% ${end}%`;
            start = end;
            return part;
        });
        $("letters-donut").style.background = total
            ? `conic-gradient(${segments.join(",")})`
            : "#e8edf5";
        $("letters-donut").setAttribute(
            "aria-label",
            rows
                .map((r) => `${r.label}: ${nf.format(r.count)} نامه`)
                .join("، ") || "نامه‌ای ارسال نشده است",
        );
        $("letters-distribution").replaceChildren(
            ...(rows.length
                ? rows.map((row) => {
                      const button = node("button", "distribution-row");
                      button.type = "button";
                      button.dataset.overviewKey = "state-" + row.state;
                      const marker = node("i");
                      marker.style.background = statusColors[row.state];
                      marker.setAttribute("aria-hidden", "true");
                      button.append(
                          marker,
                          node("span", "", row.label),
                          node("strong", "", nf.format(row.count)),
                          node(
                              "small",
                              "",
                              nf.format(
                                  Math.round(
                                      (row.count / Math.max(1, total)) * 100,
                                  ),
                              ) + "٪",
                          ),
                      );
                      button.onclick = () => filterLetters(row.state);
                      return button;
                  })
                : [emptyOverview("هنوز نامه‌ای ارسال نشده است.")]),
        );
        const max = Math.max(1, ...overview.owners.map((r) => r.count));
        $("letters-owners").replaceChildren(
            ...(overview.owners.length
                ? overview.owners.map((person) => {
                      const button = node("button", "owner-row");
                      button.type = "button";
                      button.dataset.overviewKey = "owner-" + person.id;
                      const heading = node("span", "owner-row-heading");
                      heading.append(node("span", "", person.name));
                      if (person.overdue)
                          heading.append(
                              node(
                                  "small",
                                  "owner-overdue-count",
                                  nf.format(person.overdue) + " مهلت گذشته",
                              ),
                          );
                      heading.append(
                          node("strong", "", nf.format(person.count)),
                      );
                      const track = node("span", "owner-track"),
                          bar = node("span", "owner-fill"),
                          late = node("span", "owner-late");
                      bar.style.width = (person.count / max) * 100 + "%";
                      late.style.width = (person.overdue / max) * 100 + "%";
                      track.append(bar, late);
                      button.append(heading, track);
                      button.title =
                          nf.format(person.count) +
                          " نامهٔ باز؛ " +
                          nf.format(person.overdue) +
                          " مهلت گذشته";
                      button.setAttribute(
                          "aria-label",
                          person.name + "، " + button.title,
                      );
                      button.onclick = () =>
                          filterLetters("open", person.id, person.name);
                      return button;
                  })
                : [emptyOverview("اقدام بازی برای مسئولان ثبت نشده است.")]),
        );
        $("letters-attention").replaceChildren(
            ...(overview.attention.length
                ? overview.attention.map((entry) =>
                      compactLetter(
                          entry.letter,
                          (entry.letter.waiting_on.join("، ") ||
                              "مسئول مشخص نشده") +
                              " · " +
                              (entry.age_days
                                  ? nf.format(entry.age_days) + " روز از ارسال"
                                  : "کمتر از یک روز از ارسال"),
                          entry.letter.overdue
                              ? "مهلت گذشته"
                              : entry.letter.priority_label,
                          "attention-" + entry.letter.id,
                      ),
                  )
                : [emptyOverview("نامه‌ای در انتظار اقدام یا بررسی نیست.")]),
        );
        $("letters-recent").replaceChildren(
            ...(overview.recent.length
                ? overview.recent.map((entry, i) =>
                      compactLetter(
                          entry.letter,
                          entry.actor + " · " + entry.at,
                          entry.action,
                          "recent-" + i,
                      ),
                  )
                : [emptyOverview("هنوز گردشی ثبت نشده است.")]),
        );
        if (focused)
            root.querySelector('[data-overview-key="' + focused + '"]')?.focus({
                preventScroll: true,
            });
    }
    $("letters-show-overview").onclick = () => showView(false);
    $("letters-show-followup").onclick = () => showView("followup");
    $("letters-show-list").onclick = () => filterLetters();
    $("letters-clear-filters").onclick = () => filterLetters();
    root.querySelectorAll("[data-letter-filter]").forEach(
        (button) =>
            (button.onclick = () => filterLetters(button.dataset.letterFilter)),
    );
    function paint(data) {
        items = data.items;
        for (const key of ["open", "pending", "overdue", "closed"])
            $("letters-" + key).textContent = nf.format(data.summary[key] ?? 0);
        paintOverview(data);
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
                owner: $("letters-owner").value,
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
    function applyCnyFrameChrome() {
        const cnyFrame = $("hall-cny-frame");
        if (!cnyFrame) return;

        try {
            const frameWindow = cnyFrame.contentWindow;
            const frameDocument = cnyFrame.contentDocument;
            if (
                !frameWindow ||
                frameWindow.location.origin !== location.origin ||
                !frameWindow.location.pathname.startsWith("/admin/cny-pricing") ||
                !frameDocument?.head
            ) {
                cnyFrame.classList.remove("is-chrome-pending");
                return;
            }

            frameWindow.addEventListener("beforeunload", () => {
                cnyFrame.classList.add("is-chrome-pending");
            }, { once: true });

            if (frameDocument.getElementById("hall-cny-embedded-style")) {
                cnyFrame.classList.remove("is-chrome-pending");
                return;
            }

            const stylesheet = frameDocument.createElement("link");
            stylesheet.id = "hall-cny-embedded-style";
            stylesheet.rel = "stylesheet";
            stylesheet.href = new URL(
                "/hall-management/cny-embedded.css",
                location.origin,
            ).href;
            stylesheet.addEventListener("load", () => {
                cnyFrame.classList.remove("is-chrome-pending");
            }, { once: true });
            stylesheet.addEventListener("error", () => {
                cnyFrame.classList.remove("is-chrome-pending");
            }, { once: true });
            frameDocument.head.append(stylesheet);
        } catch {
            // If the page redirects cross-origin, leave it untouched and visible.
            cnyFrame.classList.remove("is-chrome-pending");
        }
    }

    function selectTab(name, focus = false) {
        const next = name === "correspondence",
            isCny = name === "cny",
            isOrders = name === "orders";
        if (root.dataset.activeTab === name) return;
        active = next;
        root.dataset.activeTab = name;
        document.querySelectorAll("[data-hall-tab]").forEach((button) => {
            const selected = button.dataset.hallTab === name;
            button.setAttribute("aria-selected", String(selected));
            button.tabIndex = selected ? 0 : -1;
            if (selected && focus) button.focus();
        });
        $("hall-orders-panel").hidden = !isOrders;
        $("hall-letters-panel").hidden = !next;
        $("hall-cny-panel").hidden = !isCny;
        $("letters-rail").hidden = !next;
        root.querySelectorAll("[data-orders-only]").forEach(
            (e) => (e.hidden = !isOrders),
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
        if (isCny) {
            const cnyFrame = $("hall-cny-frame");
            if (cnyFrame && !cnyFrame.getAttribute("src")) {
                cnyFrame.addEventListener("load", applyCnyFrameChrome);
                cnyFrame.addEventListener("error", () => {
                    cnyFrame.classList.remove("is-chrome-pending");
                }, { once: true });
                cnyFrame.classList.add("is-chrome-pending");
                cnyFrame.setAttribute("src", cnyFrame.dataset.src);
            }
        }
    }
    const tabNames = [...root.querySelectorAll("[data-hall-tab]")].map(
        (button) => button.dataset.hallTab,
    );
    root.querySelectorAll("[data-hall-tab]").forEach((button) => {
        button.onclick = () => selectTab(button.dataset.hallTab);
        button.onkeydown = (e) => {
            if (["ArrowRight", "ArrowLeft", "Home", "End"].includes(e.key)) {
                e.preventDefault();
                const current = tabNames.indexOf(button.dataset.hallTab);
                const nextIndex =
                    e.key === "Home"
                        ? 0
                        : e.key === "End"
                          ? tabNames.length - 1
                          : (current + (e.key === "ArrowLeft" ? 1 : -1) + tabNames.length) % tabNames.length;
                selectTab(tabNames[nextIndex], true);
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
