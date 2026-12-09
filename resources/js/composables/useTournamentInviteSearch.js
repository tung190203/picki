import { ref, toValue } from 'vue';
import debounce from 'lodash.debounce';
import * as ParticipantService from '@/service/participant.js';

/**
 * Composable quản lý tìm kiếm & phân trang danh sách người chơi để mời vào giải đấu.
 */
export function useTournamentInviteSearch(tournamentIdSource) {
    const inviteGroupData = ref([]);
    const activeScope = ref('all');
    const selectedClub = ref(null);
    const searchQuery = ref('');
    const invitePage = ref(1);
    const isLoadingMoreInvite = ref(false);
    const hasMoreInvite = ref(true);

    const getInviteGroupData = async ({ loadMore = false } = {}) => {
        if (activeScope.value === 'club' && !selectedClub.value) {
            inviteGroupData.value = { result: [] };
            return;
        }

        if (isLoadingMoreInvite.value) return;

        if (!loadMore) {
            invitePage.value = 1;
            hasMoreInvite.value = true;
        }

        if (!hasMoreInvite.value) return;

        isLoadingMoreInvite.value = true;

        const subTabMap = { all: 'all', club: 'same_club', friends: 'friends' };
        const subTab = subTabMap[activeScope.value] || 'all';

        try {
            const { result, meta } = await ParticipantService.searchUsersForInvite({
                keyword: searchQuery.value || '',
                subTab,
                clubId: activeScope.value === 'club' ? selectedClub.value : null,
                tournamentId: toValue(tournamentIdSource),
                page: invitePage.value,
                perPage: 20,
            });

            if (loadMore) {
                inviteGroupData.value.result.push(...result);
            } else {
                inviteGroupData.value = { result };
            }

            if (result.length < 20 || (meta.last_page && invitePage.value >= meta.last_page)) {
                hasMoreInvite.value = false;
            } else {
                invitePage.value++;
            }
        } catch {
            if (!loadMore) {
                inviteGroupData.value = { result: [] };
            }
        } finally {
            isLoadingMoreInvite.value = false;
        }
    };

    const onSearchChange = debounce(async (query) => {
        searchQuery.value = query;
        await getInviteGroupData({ loadMore: false });
    }, 300);

    const onScopeChange = async (scope) => {
        activeScope.value = scope;
        await getInviteGroupData({ loadMore: false });
    };

    const onClubChange = async (clubId) => {
        selectedClub.value = clubId;
        await getInviteGroupData({ loadMore: false });
    };

    const loadMoreInviteUsers = async () => {
        await getInviteGroupData({ loadMore: true });
    };

    return {
        inviteGroupData,
        activeScope,
        selectedClub,
        searchQuery,
        invitePage,
        isLoadingMoreInvite,
        hasMoreInvite,
        getInviteGroupData,
        onSearchChange,
        onScopeChange,
        onClubChange,
        loadMoreInviteUsers,
    };
}
