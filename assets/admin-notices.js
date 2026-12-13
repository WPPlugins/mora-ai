(function () {
    "use strict";

    if (typeof window.morawpNotices !== "object") {
        return;
    }

    document.addEventListener("click", function (event) {
        var actionButton = event.target.closest(".morawp-notice__action");
        if (actionButton && actionButton.dataset.morawpUrl) {
            window.location.assign(actionButton.dataset.morawpUrl);
            return;
        }

        var dismissButton = event.target.closest(".morawp-notice .notice-dismiss");
        if (!dismissButton) {
            return;
        }

        var notice = dismissButton.closest(".morawp-notice");
        if (!notice) {
            return;
        }

        if (!notice.dataset.morawpNoticeId || !notice.dataset.morawpNoticeFingerprint) {
            return;
        }

        var body = new URLSearchParams({
            action: window.morawpNotices.action,
            nonce: window.morawpNotices.nonce,
            notice_id: notice.dataset.morawpNoticeId || "",
            fingerprint: notice.dataset.morawpNoticeFingerprint || "",
        });

        window.fetch(window.morawpNotices.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
            body: body.toString(),
        }).catch(function () {
            // WordPress already dismisses the notice visually. Persistence can retry later.
        });
    });
}());
