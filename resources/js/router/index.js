import { createRouter, createWebHistory } from 'vue-router'
import { route } from './router'
import { LOCAL_STORAGE_KEY, LOCAL_STORAGE_USER, ROLE } from "@/constants/index.js"
import { applyTheme } from '@/utils/theme.js'

const router = createRouter({
  history: createWebHistory(),
  routes: route,
  scrollBehavior(to, from, savedPosition) {
    return { top: 0 }
  }
});

router.beforeEach((to, from, next) => {
  const loginToken = localStorage.getItem(LOCAL_STORAGE_KEY.LOGIN_TOKEN);
  const savedUser = localStorage.getItem(LOCAL_STORAGE_USER.USER);
  const user = savedUser ? JSON.parse(savedUser) : null;
  const userRole = user?.role;
  const isSuperAdmin = user?.is_super_admin === true;
  const hasSeenOnboarding = localStorage.getItem(LOCAL_STORAGE_KEY.ONBOARDING) === "true";

  const isDefaultName = !user?.full_name || /^picki([\s_-]*u?s*e*r*|\d+|$)/i.test(String(user.full_name).trim());
  const isProfileIncomplete = Boolean(user && ((user.is_profile_completed == 0 || user.is_profile_completed === false) || isDefaultName));

  const publicPages = [
    "login", "register", "verify-email", "verify",
    "forgot-password", "reset-password", "login-success", "privacy-policy", "onboarding", 'complete-registration', 'verify-change-password', 'reset-password', 'tournament-landing',
    'pairing-wheel', 'group-draw-wheel', 'public-live-score', 'public-dispatch-tv'
  ];

  if (!loginToken) {
    const onboardingWhitelist = ["onboarding", "privacy-policy", "tournament-landing", "tournament-detail", "pairing-wheel", "group-draw-wheel", "public-live-score", "public-dispatch-tv"];

    if (!hasSeenOnboarding && !onboardingWhitelist.includes(to.name)) {
      return next({ name: "onboarding", query: { redirect: to.fullPath }});
    }
  
    if (!publicPages.includes(to.name)) {
      // Anonymous user sharing /tournament-detail/:id -> send to public landing page,
      // but remember the original URL so login can bounce them back to the detail page.
      if (to.name === 'tournament-detail' && to.params.id) {
        return next({
          name: "tournament-landing",
          params: { id: to.params.id },
          query: { ...to.query, redirect: to.fullPath }
        });
      }
      return next({ name: "login", query: { redirect: to.fullPath } });
    }
  }

  // Mandatory redirect to update-profile if user profile is incomplete or using default PickiUser name
  if (loginToken && isProfileIncomplete) {
    const profileAllowedPages = ["complete-profile", "update-profile", "privacy-policy", "tournament-landing", "pairing-wheel", "group-draw-wheel", "public-live-score", "public-dispatch-tv", "login-success"];
    if (!profileAllowedPages.includes(to.name)) {
      return next({ name: "update-profile" });
    }
  }

  if (loginToken && publicPages.includes(to.name) && !["privacy-policy", "tournament-landing", "pairing-wheel", "group-draw-wheel", "public-live-score", "public-dispatch-tv"].includes(to.name)) {
    if (isProfileIncomplete) {
      return next({ name: "update-profile" });
    }
    switch (userRole) {
      case ROLE.ADMIN:
        return next({ name: "dashboard" });
      case ROLE.REFEREE:
        return next({ name: "referee.dashboard" });
      case ROLE.PLAYER:
        return next({ name: "dashboard" });
      default:
        return next({ name: "dashboard" });
    }
  }

  if (loginToken && to.meta?.requiresAdmin && !isSuperAdmin) {
    return next({ name: "forbidden" });
  }

  next();
});

router.afterEach(() => {
  applyTheme();
});

export default router;