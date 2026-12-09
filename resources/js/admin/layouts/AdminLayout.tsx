import { Head, Link, router, usePage } from "@inertiajs/react";
import { useEffect, useState, type ReactNode } from "react";
import { Logo } from "../components/Logo";
import type { SharedProps } from "../types";

type NavItem = {
    label: string;
    href: string;
    ability: string;
    match: string;
    external?: boolean;
};
type NavSection = { title: string; items: NavItem[] };

const NAV: NavSection[] = [
    {
        title: "Platform",
        items: [
            {
                label: "Overview",
                href: "/admin",
                ability: "companies.view",
                match: "/admin$",
            },
            {
                label: "Companies",
                href: "/admin/companies",
                ability: "companies.view",
                match: "/admin/companies",
            },
            {
                label: "Users",
                href: "/admin/users",
                ability: "users.view",
                match: "/admin/users",
            },
            {
                label: "Numbers & health",
                href: "/admin/numbers",
                ability: "companies.view",
                match: "/admin/numbers",
            },
        ],
    },
    {
        // Staff-only (engage.own_numbers.staff): hidden from everyone else.
        title: "Settings",
        items: [
            {
                label: "Numbers",
                href: "/admin/settings/numbers",
                ability: "numbers.connect",
                match: "/admin/settings/numbers",
            },
        ],
    },
    {
        title: "Revenue",
        items: [
            {
                label: "Subscriptions",
                href: "/admin/subscriptions",
                ability: "billing.view",
                match: "/admin/subscriptions",
            },
            {
                label: "Plans",
                href: "/admin/plans",
                ability: "billing.view",
                match: "/admin/plans",
            },
            {
                label: "Invoices",
                href: "/admin/invoices",
                ability: "billing.view",
                match: "/admin/invoices",
            },
            {
                label: "Inquiries",
                href: "/admin/inquiries",
                ability: "inquiries.view",
                match: "/admin/inquiries",
            },
        ],
    },
    {
        title: "Operations",
        items: [
            {
                label: "Audit log",
                href: "/admin/audit-log",
                ability: "audit.view",
                match: "/admin/audit-log",
            },
            {
                label: "Webhooks",
                href: "/admin/webhooks",
                ability: "system.view",
                match: "/admin/webhooks",
            },
            {
                label: "Conversions to Meta",
                href: "/admin/conversions",
                ability: "system.view",
                match: "/admin/conversions",
            },
            {
                label: "Platform team",
                href: "/admin/team",
                ability: "team.manage",
                match: "/admin/team",
            },
            {
                label: "Security",
                href: "/admin/security",
                ability: "companies.view",
                match: "/admin/security",
            },
            {
                label: "Queues",
                href: "/horizon",
                ability: "system.view",
                match: "^$",
                external: true,
            },
        ],
    },
];

export default function AdminLayout({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    const { auth, flash, env, newInquiries, ownNumberAlerts, alerts } =
        usePage<SharedProps>().props;
    const url = usePage().url.split("?")[0] ?? "";
    const [toast, setToast] = useState<{
        tone: "good" | "bad";
        text: string;
    } | null>(null);
    const [menuOpen, setMenuOpen] = useState(false);

    useEffect(() => {
        const text = flash.success ?? flash.error;
        if (!text) return;
        setToast({ tone: flash.success ? "good" : "bad", text });
        const t = setTimeout(() => setToast(null), 5000);
        return () => clearTimeout(t);
    }, [flash.success, flash.error]);

    const abilities = auth.admin?.abilities ?? [];

    return (
        <div className="min-h-screen lg:grid lg:grid-cols-[232px_1fr]">
            <Head title={title} />
            <aside
                className={`${menuOpen ? "block" : "hidden"} bg-side text-side-ink lg:sticky lg:top-0 lg:block lg:h-screen`}
            >
                <div className="px-5 py-5">
                    <Logo className="h-7 w-auto" />
                    <div className="mt-1.5 text-[12px] text-side-muted">
                        Super Admin
                    </div>
                </div>
                <nav className="space-y-5 px-3 pb-6" aria-label="Admin">
                    {NAV.map((section) => {
                        const items = section.items.filter((i) =>
                            abilities.includes(i.ability),
                        );
                        if (items.length === 0) return null;
                        return (
                            <div key={section.title}>
                                <div className="px-2 pb-1.5 text-[12px] font-semibold text-side-muted">
                                    {section.title}
                                </div>
                                <ul className="space-y-0.5">
                                    {items.map((item) => {
                                        const active = new RegExp(
                                            item.match,
                                        ).test(url);
                                        const cls = `flex items-center rounded-lg px-2.5 py-2 text-[13.5px] font-medium ${
                                            active
                                                ? "bg-side-2 text-white"
                                                : "hover:bg-side-2 hover:text-white"
                                        }`;
                                        return (
                                            <li key={item.href}>
                                                {item.external ? (
                                                    <a
                                                        href={item.href}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className={cls}
                                                    >
                                                        {item.label}
                                                        <span className="ml-auto text-[11px] text-side-muted">
                                                            opens Horizon
                                                        </span>
                                                    </a>
                                                ) : (
                                                    <Link
                                                        href={item.href}
                                                        className={cls}
                                                        aria-current={
                                                            active
                                                                ? "page"
                                                                : undefined
                                                        }
                                                    >
                                                        {item.label}
                                                        {item.href ===
                                                            "/admin/inquiries" &&
                                                            (newInquiries ??
                                                                0) > 0 && (
                                                                <span
                                                                    className="ml-auto rounded-full bg-warn px-1.5 text-[11px] leading-5 font-bold text-white"
                                                                    aria-label={`${newInquiries} new`}
                                                                >
                                                                    {
                                                                        newInquiries
                                                                    }
                                                                </span>
                                                            )}
                                                        {item.href ===
                                                            "/admin/settings/numbers" &&
                                                            (ownNumberAlerts ??
                                                                0) > 0 && (
                                                                <span
                                                                    className="ml-auto rounded-full bg-bad px-1.5 text-[11px] leading-5 font-bold text-white"
                                                                    aria-label={`${ownNumberAlerts} need attention`}
                                                                >
                                                                    {
                                                                        ownNumberAlerts
                                                                    }
                                                                </span>
                                                            )}
                                                    </Link>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        );
                    })}
                </nav>
            </aside>

            <div className="min-w-0">
                <header className="sticky top-0 z-10 flex h-14 items-center gap-3 border-b border-line bg-white/90 px-4 backdrop-blur lg:px-8">
                    <button
                        className="rounded-lg border border-line px-2.5 py-1 text-[13px] lg:hidden"
                        onClick={() => setMenuOpen((v) => !v)}
                    >
                        Menu
                    </button>
                    {env !== "production" && (
                        <span className="rounded-md bg-warn-bg px-2 py-0.5 text-[12px] font-semibold text-warn">
                            {env}
                        </span>
                    )}
                    <div className="ml-auto flex items-center gap-3">
                        <AlertBell alerts={alerts} />
                        <div className="text-right leading-tight">
                            <div className="text-[13.5px] font-semibold">
                                {auth.admin?.name}
                            </div>
                            <div className="text-[12px] text-muted">
                                {auth.admin?.role_label}
                            </div>
                        </div>
                        <button
                            onClick={() => router.post("/admin/logout")}
                            className="rounded-lg px-2.5 py-1.5 text-[13px] font-semibold text-muted hover:bg-line-2 hover:text-ink"
                        >
                            Sign out
                        </button>
                    </div>
                </header>
                <main className="mx-auto max-w-[1240px] px-4 py-6 lg:px-8">
                    {children}
                </main>
            </div>

            {toast && (
                <div
                    role="status"
                    className={`fixed right-5 bottom-5 z-50 max-w-sm rounded-lg px-4 py-3 text-[13.5px] font-semibold shadow-lg ${
                        toast.tone === "good"
                            ? "bg-ink text-white"
                            : "bg-bad text-white"
                    }`}
                >
                    {toast.text}
                </div>
            )}
        </div>
    );
}

/** In-app alerts (the daily own-number check and the like); opening the list marks them read. */
function AlertBell({ alerts }: { alerts: SharedProps["alerts"] }) {
    const [open, setOpen] = useState(false);
    const unread = alerts?.unread ?? 0;
    const items = alerts?.items ?? [];

    const toggle = () => {
        setOpen((v) => !v);
        if (!open && unread > 0) {
            router.post(
                "/admin/alerts/read",
                {},
                { preserveScroll: true, preserveState: true, only: ["alerts"] },
            );
        }
    };

    return (
        <div className="relative">
            <button
                onClick={toggle}
                aria-label={unread > 0 ? `Alerts, ${unread} unread` : "Alerts"}
                aria-expanded={open}
                className="relative rounded-lg p-2 text-muted hover:bg-line-2 hover:text-ink"
            >
                <svg
                    viewBox="0 0 24 24"
                    className="h-5 w-5"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="1.8"
                    aria-hidden="true"
                >
                    <path
                        d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                    />
                    <path
                        d="M10.3 21a1.94 1.94 0 0 0 3.4 0"
                        strokeLinecap="round"
                    />
                </svg>
                {unread > 0 && (
                    <span className="absolute -top-0.5 -right-0.5 min-w-[18px] rounded-full bg-bad px-1 text-center text-[11px] leading-[18px] font-bold text-white">
                        {unread}
                    </span>
                )}
            </button>
            {open && (
                <div className="absolute right-0 z-30 mt-2 w-[min(360px,calc(100vw-32px))] rounded-card border border-line bg-white shadow-lg">
                    <div className="border-b border-line-2 px-4 py-2.5 text-[13px] font-semibold">
                        Alerts
                    </div>
                    {items.length === 0 ? (
                        <p className="px-4 py-6 text-center text-[13px] text-muted">
                            No alerts.
                        </p>
                    ) : (
                        <ul className="max-h-[60vh] divide-y divide-line-2 overflow-y-auto">
                            {items.map((a) => (
                                <li
                                    key={a.id}
                                    className={`px-4 py-3 text-[13px] ${a.read ? "" : "bg-bad-bg/40"}`}
                                >
                                    <div className="flex items-baseline justify-between gap-2">
                                        <b>{a.title}</b>
                                        <span className="shrink-0 text-[12px] text-muted">
                                            {new Date(
                                                a.created_at,
                                            ).toLocaleString()}
                                        </span>
                                    </div>
                                    <p className="mt-1 whitespace-pre-line text-ink-2">
                                        {a.body}
                                    </p>
                                    {a.path && (
                                        <Link
                                            href={a.path}
                                            className="mt-1 inline-block font-semibold text-brand hover:underline"
                                            onClick={() => setOpen(false)}
                                        >
                                            Open
                                        </Link>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
