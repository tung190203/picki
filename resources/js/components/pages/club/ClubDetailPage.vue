<template>
    <div class="p-3 sm:p-4 md:p-6 mx-auto w-full max-w-8xl rounded-md flex flex-col overflow-y-auto">
        <!-- Loading Skeleton -->
        <ClubDetailSkeleton v-if="isInitialLoading" />

        <template v-else>
            <!-- Global Backdrop for menu closing -->
            <div v-if="isMenuOpen || isChangeClubOpen || isCreateActivityMenuOpen" class="fixed inset-0 z-[35]"
                @click="closeMenu">
            </div>
            <!-- Admin/Staff View -->
            <div v-if="hasAnyRole(['admin', 'manager', 'secretary', 'treasurer'])"
                class=" text-white rounded-[8px] shadow-lg px-3 sm:px-4 md:px-6 pt-3 sm:pt-4 md:pt-4 pb-4 sm:pb-6 relative flex flex-col justify-between aspect-[4/1] sm:aspect-[5/2] bg-cover bg-center"
                :style="{ backgroundImage: `url(${club.profile?.cover_image_url || Background})` }">
                <!-- Overlay to improve readability on white backgrounds -->
                <div class="absolute inset-0 backdrop-blur-[1px] z-10 rounded-[8px]"
                    style="background: linear-gradient(to bottom, rgba(0, 0, 0, 0.12), rgba(0, 0, 0, 0.38))"></div>

                <div class="flex items-center justify-between relative z-40">
                    <div class="flex items-center space-x-3 sm:space-x-4">
                        <div class="bg-white/10 p-1.5 sm:p-2 rounded-full cursor-pointer hover:bg-white/20 transition-colors"
                            @click="goBack">
                            <ArrowLeftIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>

                        <!-- Logo Container -->
                        <div class="relative">
                            <img v-if="club.logo_url" :src="club.logo_url"
                                class="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 rounded-full object-cover border-2 border-white/20 shadow-sm" />
                            <div v-else
                                class="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 rounded-full bg-red-100 text-[#D72D36] flex items-center justify-center font-bold text-xl sm:text-2xl border-2 border-white/20">
                                {{ club.name?.charAt(0).toUpperCase() }}
                            </div>
                            <!-- Verify Badge -->
                            <div v-if="club.is_verified"
                                class="absolute bottom-0 right-0 bg-[#4392E0] rounded-full p-0.5 border border-white shadow-sm">
                                <VerifyIcon class="w-3 h-3 sm:w-4 sm:h-4 text-white" />
                            </div>
                        </div>

                        <div class="flex flex-col">
                            <h1 class="text-2xl sm:text-3xl md:text-4xl font-bold leading-tight">{{ club.name }}</h1>
                            <p class="text-white text-xs sm:text-sm font-medium bg-black/40 px-3 py-1 sm:px-4 sm:py-1 rounded-md w-fit">{{ getRoleName(currentUserRole) }}</p>
                        </div>
                    </div>

                    <div class="flex items-center flex-wrap gap-1">
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors"
                            @click="toggleChangeClub" v-if="myClubs.length > 0">
                            <ChangeCircleIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>
                        <div v-else class="text-white/70 text-xs sm:text-sm font-medium px-2">
                            Chưa có CLB nào
                        </div>
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors"
                            @click="inviteMembers">
                            <UserPlusIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors relative"
                            @click="openGuestsModal" v-tooltip="'Khách của CLB'">
                            <UserGroupIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors"
                            @click="shareClub">
                            <ShareIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors"
                            @click="handleCampaign">
                            <CampaignIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>
                        <div class="p-1.5 sm:p-2 cursor-pointer hover:bg-white/10 rounded-full transition-colors"
                            @click="toggleMenu">
                            <EllipsisVerticalIcon class="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                        </div>

                        <div v-if="isMenuOpen"
                            class="absolute right-0 top-12 sm:top-14 w-56 bg-white rounded-xl shadow-2xl py-2 z-50 text-gray-800 border border-gray-100 animate-in fade-in zoom-in duration-200">
                            <!-- Add admin specific menu items if needed, for now reuse existing -->
                            <button v-if="hasAnyRole(['admin', 'secretary'])"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-gray-100 transition-colors"
                                @click="openEditModal">
                                <EditNoteIcon class="w-4 h-4 sm:w-5 sm:h-5 text-gray-500" />
                                <span class="font-medium">Chỉnh sửa</span>
                            </button>
                            <button
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-gray-100 transition-colors"
                                @click="openZaloModal">
                                <ZaloIcon class="w-4 h-4 sm:w-5 sm:h-5 text-gray-500" />
                                <span class="font-medium">Thêm nhóm Zalo</span>
                            </button>
                            <button v-if="currentUserRole === 'admin' && adminCount === 1"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-gray-100 transition-colors"
                                @click="openTransferModal">
                                <CompareArrowsIcon class="w-4 h-4 sm:w-5 sm:h-5 text-gray-500" />
                                <span class="font-medium">Nhượng CLB</span>
                            </button>
                            <button
                                v-if="(currentUserRole === 'admin' && adminCount > 1) || hasAnyRole(['manager', 'secretary', 'treasurer'])"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-[#FBEAEA] transition-colors"
                                @click="leaveClub">
                                <ArrowRightOnRectangleIcon class="w-4 h-4 sm:w-5 sm:h-5 text-[#D72D36]" />
                                <span class="font-medium text-[#D72D36]">Rời CLB</span>
                            </button>
                            <button v-if="isAppAdmin"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-[#FBEAEA] transition-colors"
                                @click="deleteClub">
                                <TrashIcon class="w-4 h-4 sm:w-5 sm:h-5 text-[#D72D36]" />
                                <span class="font-medium text-[#D72D36]">Xoá CLB</span>
                            </button>
                            <button v-else-if="hasAnyRole(['admin'])"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-[#FBEAEA] transition-colors"
                                @click="openRequestDeleteClub">
                                <TrashIcon class="w-4 h-4 sm:w-5 sm:h-5 text-[#D72D36]" />
                                <span class="font-medium text-[#D72D36]">Đề nghị xoá CLB</span>
                            </button>
                        </div>
                        <div v-if="isChangeClubOpen"
                            class="absolute right-0 top-12 sm:top-14 w-56 bg-white rounded-xl shadow-2xl z-50 text-gray-800 border border-gray-100 animate-in fade-in zoom-in duration-200">
                            <div class="py-2 max-h-48 overflow-y-auto custom-scrollbar">
                                <template v-for="item in myClubs" :key="item.id">
                                    <div class="flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 hover:bg-gray-100 transition-colors cursor-pointer"
                                        @click="changeClub(item)">
                                        <img v-if="item.logo_url" :src="item.logo_url" alt=""
                                            class="w-7 h-7 sm:w-8 sm:h-8 rounded-full object-cover">
                                        <div v-else
                                            class="w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-red-100 text-[#D72D36] flex items-center justify-center font-bold text-xs">
                                            {{ item.name.charAt(0).toUpperCase() }}
                                        </div>
                                        <span class="font-medium text-sm sm:text-base truncate" v-tooltip="item.name">{{ item.name }}</span>
                                        <span v-if="item.id == clubId"
                                            class="ml-auto text-[10px] bg-green-50 text-green-600 px-1.5 py-0.5 rounded-full font-bold uppercase whitespace-nowrap">
                                            hiện tại
                                        </span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Stats Cards -->
                <div class="grid grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 md:gap-6 mt-8 relative z-20">
                    <div v-for="(stat, index) in statsAdmin" :key="index"
                        class="bg-[#3E414C]/80 backdrop-blur-md rounded-2xl p-3 sm:p-4 md:p-6 border border-white/5 shadow-inner">
                        <p class="text-xs sm:text-sm font-semibold text-gray-300 mb-2 uppercase tracking-wide">{{ stat.label }}</p>
                        <div class="flex items-baseline space-x-1">
                            <span class="text-2xl sm:text-3xl md:text-4xl font-bold">{{ stat.value }}</span>
                            <span class="text-xs sm:text-sm font-medium opacity-60 ml-2" :class="stat.unitClass">{{ stat.unit
                            }}</span>
                        </div>
                    </div>
                </div>

                <!-- Background Pattern -->
                <div class="absolute inset-0 opacity-10 pointer-events-none">
                    <div class="absolute inset-0 bg-repeat bg-center"
                        style="background-image: url('data:image/svg+xml,%3Csvg width=&quot;20&quot; height=&quot;20&quot; viewBox=&quot;0 0 20 20&quot; xmlns=&quot;http://www.w3.org/2000/svg&quot;%3E%3Cpath d=&quot;M0 0h10v10H0zM10 10h10v10H10z&quot; fill=&quot;%23ffffff&quot; fill-opacity=&quot;0.1&quot;/%3E%3C/svg%3E')">
                    </div>
                </div>
            </div>

            <!-- Member/Guest View (Existing) -->
            <div v-else
                class="bg-club-default text-white rounded-[8px] shadow-lg p-3 sm:p-4 md:p-6 relative flex flex-col justify-between aspect-[4/1] sm:aspect-[5/2] bg-cover bg-center"
                :style="{ backgroundImage: `url(${club.profile?.cover_image_url || Background})` }">
                <!-- Overlay for readability -->
                <div class="absolute inset-0 backdrop-blur-[1px] z-10 rounded-[8px]"
                    style="background: linear-gradient(to bottom, rgba(0, 0, 0, 0.12), rgba(0, 0, 0, 0.38))"></div>

                <div class="flex items-center justify-between relative z-40">
                    <div>
                        <ArrowLeftIcon class="w-5 h-5 sm:w-6 sm:h-6 cursor-pointer text-white" @click="goBack" />
                    </div>
                    <div class="flex items-center space-x-1 relative">
                        <ShareIcon class="w-5 h-5 sm:w-6 sm:h-6 cursor-pointer text-white" @click="shareClub" />
                        <EllipsisVerticalIcon class="w-7 h-7 sm:w-9 sm:h-9 cursor-pointer text-white" @click="toggleMenu" />

                        <!-- Dropdown Menu -->
                        <div v-if="isMenuOpen"
                            class="absolute right-0 top-10 sm:top-12 w-56 bg-white rounded-xl shadow-2xl py-2 z-50 text-gray-800 border border-gray-100 animate-in fade-in zoom-in duration-200">
                            <button
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-gray-100 transition-colors"
                                @click="openNotification" v-if="is_joined">
                                <BellIcon class="w-4 h-4 sm:w-5 sm:h-5 text-gray-500" />
                                <span class="font-medium">Thông báo</span>
                            </button>
                            <button
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-gray-100 transition-colors" @click="handleReportClub">
                                <InformationCircleIcon class="w-4 h-4 sm:w-5 sm:h-5 text-gray-500" />
                                <span class="font-medium">Báo cáo CLB</span>
                            </button>
                            <button v-if="isAppAdmin"
                                class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base hover:bg-[#FBEAEA] transition-colors"
                                @click="deleteClub">
                                <TrashIcon class="w-4 h-4 sm:w-5 sm:h-5 text-[#D72D36]" />
                                <span class="font-medium text-[#D72D36]">Xoá CLB</span>
                            </button>
                            <div class="h-px bg-gray-100 my-1 mx-2"></div>
                            <button class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-3 text-sm sm:text-base transition-colors rounded-lg"
                                @click="leaveClub" :class="is_joined
                                    ? 'hover:bg-red-50 text-red-600 cursor-pointer'
                                    : 'text-gray-400 bg-gray-100 cursor-not-allowed'
                                    " :disabled="!is_joined">
                                <ArrowLeftOnRectangleIcon class="w-4 h-4 sm:w-5 sm:h-5"
                                    :class="is_joined ? 'text-red-600' : 'text-gray-400'" />
                                <span class="font-medium">
                                    Rời câu lạc bộ
                                </span>
                            </button>
                        </div>
                    </div>
                </div>
                <div class="flex items-center relative z-20">
                    <div>
                        <div v-if="club.profile?.address"
                            class="flex items-center space-x-2 relative rounded-full overflow-hidden bg-white w-fit text-black py-1 px-2 mb-2">
                            <MapPinIcon class="w-4 h-4 sm:w-5 sm:h-5" />
                            <div class="text-xs sm:text-sm font-semibold">{{ club.profile.address }}</div>
                        </div>
                        <div class="flex items-center space-x-3 sm:space-x-4 mb-2">
                             <!-- Logo Container -->
                            <div class="relative">
                                <img v-if="club.logo_url" :src="club.logo_url"
                                    class="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 rounded-full object-cover border-2 border-white/20 shadow-sm" />
                                <div v-else
                                    class="w-12 h-12 sm:w-14 sm:h-14 md:w-16 md:h-16 rounded-full bg-red-100 text-[#D72D36] flex items-center justify-center font-bold text-xl sm:text-2xl border-2 border-white/20">
                                    {{ club.name?.charAt(0).toUpperCase() }}
                                </div>
                                <!-- Verify Badge -->
                                <div v-if="club.is_verified"
                                    class="absolute bottom-0 right-0 bg-[#4392E0] rounded-full p-0.5 border border-white shadow-sm">
                                    <VerifyIcon class="w-3 h-3 sm:w-4 sm:h-4 text-white" />
                                </div>
                            </div>

                            <div class="flex flex-col">
                                <h1 class="text-2xl sm:text-3xl md:text-4xl lg:text-[44px] font-bold leading-tight">{{ club.name }}</h1>
                                <p class="text-white/70 text-xs sm:text-sm font-medium">{{ is_joined ? getRoleName(currentUserRole) : 'Khách' }}</p>
                            </div>
                            <span v-if="club.recruitment_status === 'open'"
                                class="inline-flex items-center gap-1 self-start px-2.5 py-1 rounded-full bg-[#00B377] text-white text-[10px] sm:text-xs font-bold uppercase tracking-wider shadow-sm">
                                <span class="w-1.5 h-1.5 rounded-full bg-white animate-pulse"></span>
                                Đang tuyển thành viên
                            </span>
                        </div>
                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 sm:gap-3 w-full sm:w-auto" v-if="!is_joined && !isRecruitmentClosed">
                            <template v-if="club.has_invitation">
                                <Button size="md" color="success"
                                    class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-[#00B377] border border-[#00B377] text-white hover:bg-[#009664] hover:border-[#009664] flex gap-2"
                                    @click.stop="acceptJoinClubInvitation">
                                    Đồng ý
                                </Button>
                                <Button size="md" color="danger"
                                    class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-[#D72D36] border border-[#D72D36] text-white hover:bg-[#b5222a] hover:border-[#b5222a] flex gap-2"
                                    @click.stop="rejectJoinClubInvitation">
                                    Từ chối
                                </Button>
                            </template>
                            <template v-else-if="!club.has_pending_request">
                                <Button size="md" color="danger"
                                    class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-[#D72D36] border border-[#D72D36] text-white hover:bg-white hover:text-[#D72D36] flex gap-2"
                                    @click.stop="joinClubRequest">
                                    <PlusIcon class="w-4 h-4 sm:w-5 sm:h-5" />
                                    Tham gia CLB
                                </Button>
                            </template>
                            <template v-else>
                                <Button size="md" color="danger"
                                    class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-[#D72D36] border border-[#D72D36] text-white hover:bg-white hover:text-[#D72D36] flex gap-2"
                                    @click.stop="cancelJoinRequest">
                                    Hủy tham gia
                                </Button>
                            </template>
                            <Button v-if="!club.is_following" size="md" color="white"
                                class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-white border border-white text-[#3E414C] hover:bg-gray-100 flex gap-2"
                                @click.stop="followClub" :disabled="isFollowingLoading">
                                <BellAlertIcon class="w-4 h-4 sm:w-5 sm:h-5" />
                                Theo dõi
                            </Button>
                            <Button v-else size="md" color="white"
                                class="w-full sm:w-auto px-4 py-2 sm:px-6 sm:py-3 text-sm sm:text-base bg-[#3E414C] border border-[#3E414C] text-white hover:bg-[#2A2D36] hover:border-[#2A2D36] flex gap-2"
                                @click.stop="unfollowClub" :disabled="isFollowingLoading">
                                <BellSlashIcon class="w-4 h-4 sm:w-5 sm:h-5" />
                                Đang theo dõi
                            </Button>
                            <Button v-if="is_joined || club.profile?.qr_zalo_enabled || club.profile?.zalo_link_enabled" size="md"
                                color="white" class="w-full sm:w-auto bg-[#FBEAEB] rounded-full p-2 sm:p-2.5" @click="openClubChat">
                                <MessageIcon class="w-5 h-5 sm:w-6 sm:h-6 text-[#D72D36]" />
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="grid grid-cols-12 gap-3 sm:gap-4 md:gap-6 py-3 sm:py-4 md:py-4">
                <div class="col-span-12 lg:col-span-8 order-2 lg:order-1">
                    <div v-if="is_joined">
                        <div class="flex flex-col sm:flex-row sm:items-baseline sm:justify-between gap-1 sm:gap-0">
                            <h2 class="text-lg sm:text-xl md:text-2xl text-[#838799] font-semibold uppercase mb-2 sm:mb-4">Thông báo</h2>
                            <p class="text-[#D72D36] text-sm sm:text-base font-semibold cursor-pointer" @click="openNotification">Xem tất cả
                            </p>
                        </div>
                        <template v-if="pinnedNotifications.length > 0">
                            <NotificationCard v-for="(notification, index) in pinnedNotifications" :key="index"
                                :data="notification"
                                :is-admin="hasAnyRole(['admin', 'manager', 'secretary'])"
                                @unpin="handleUnpinNotification"
                                @pin="handlePinNotification"
                                @click="handleNotificationClick(notification)" />
                        </template>
                        <div v-else class="p-3 sm:p-4 text-center">
                            <p class="text-sm sm:text-base text-[#838799]">Hiện chưa có thông báo ghim nào</p>
                        </div>
                    </div>
                    <div v-if="is_joined">
                        <div class="flex flex-col sm:flex-row sm:items-baseline sm:justify-between gap-1 sm:gap-0">
                            <h2 class="text-lg sm:text-xl md:text-2xl text-[#838799] font-semibold uppercase mb-2 sm:mb-4">Lịch hoạt động</h2>
                            <div class="relative flex items-center gap-3">
                                <p class="text-[#D72D36] text-sm sm:text-base font-semibold cursor-pointer" @click="openActivityModal">Xem tất cả
                                </p>
                                <button v-if="hasAnyRole(['admin', 'manager', 'secretary'])"
                                    class="flex items-center gap-1 px-3 py-1.5 rounded-lg bg-[#D72D36] text-white text-xs sm:text-sm font-semibold hover:bg-[#c4252e] transition-colors"
                                    @click="toggleCreateActivityMenu">
                                    <PlusIcon class="w-4 h-4" />
                                    Tạo hoạt động
                                </button>
                                <div v-if="isCreateActivityMenuOpen"
                                    class="absolute right-0 top-10 w-56 bg-white rounded-xl shadow-2xl py-2 z-50 text-gray-800 border border-gray-100">
                                    <button class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-2.5 text-sm hover:bg-gray-100 transition-colors"
                                        @click="goToCreate('activity')">
                                        <CalendarDaysIcon class="w-4 h-4 text-gray-500" />
                                        <span class="font-medium">Tạo hoạt động câu lạc bộ</span>
                                    </button>
                                    <button class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-2.5 text-sm hover:bg-gray-100 transition-colors"
                                        @click="goToCreate('tournament')">
                                        <TrophyIcon class="w-4 h-4 text-gray-500" />
                                        <span class="font-medium">Tạo giải</span>
                                    </button>
                                    <button class="w-full flex items-center space-x-3 px-3 py-2 sm:px-4 sm:py-2.5 text-sm hover:bg-gray-100 transition-colors"
                                        @click="goToCreate('mini_tournament')">
                                        <BoltIcon class="w-4 h-4 text-gray-500" />
                                        <span class="font-medium">Tạo kèo</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                        <template v-if="activities.length > 0">
                            <ActivityScheduleCard v-for="(item, index) in activities" :key="index" v-bind="item"
                                @click-card="goToContentDetail(item, item)"
                                @edit="handleEditActivity(item)"
                                @register="handleRegisterActivity(item)"
                                @cancel-join="handleCancelJoinActivity(item)"
                                @self-absent="handleSelfAbsentActivity(club.id, item.id)"
                                @check-in="handleSelfCheckInActivity(club.id, item.id)" />
                        </template>
                        <div v-else class="p-3 sm:p-4 text-center">
                            <p class="text-sm sm:text-base text-[#838799]">Hiện chưa có lịch thi đấu</p>
                        </div>
                    </div>
                    <ClubInfoTabs :club="club" :isJoined="is_joined" :currentUserRole="currentUserRole"
                        :top-three="topThree" :leaderboard="leaderboard" :leaderboard-meta="leaderboardMeta"
                        :leaderboard-loading="isLeaderboardLoading"
                        :is-saving="isUpdatingIntro"
                        @leaderboard-page-change="handleLeaderboardPageChange" @tab-change="handleTabChange"
                        @refresh-club="getClubDetail"
                        @update-intro="handleUpdateIntro"
                        @update-rules="handleUpdateRules"
                        @update-schedule="handleUpdateSchedule" />
                </div>
                <div class="col-span-12 lg:col-span-4 space-y-4 order-1 lg:order-2">
                    <div class="max-w-3xl mx-auto" v-if="!hasAnyRole(['admin', 'manager', 'secretary', 'treasurer'])">
                        <div class="bg-white dark:bg-[#161F33] border border-gray-100 dark:border-slate-800 rounded-2xl shadow-md p-3 sm:p-4 md:p-6">
                            <div class="grid grid-cols-3 divide-x divide-gray-200 dark:divide-slate-800 text-center">
                                <div v-for="(stat, index) in clubStats" :key="index"
                                    class="flex flex-col items-center gap-2">
                                    <div class="text-[#D72D36] dark:text-red-400 h-10 sm:h-12 flex items-center justify-center">
                                        <component :is="stat.icon" class="w-8 h-8 sm:w-10 sm:h-10 md:w-12 md:h-12" />
                                    </div>
                                    <div class="text-sm sm:text-base font-semibold text-gray-800 dark:text-slate-100">{{ statsValue[stat.key] }}</div>
                                    <div class="text-xs sm:text-sm text-[#838799] dark:text-slate-400">{{ stat.label }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="max-w-3xl mx-auto"
                        v-if="hasAnyRole(['admin', 'manager', 'secretary', 'treasurer', 'member'])">
                        <div class="bg-white dark:bg-[#161F33] border border-gray-100 dark:border-slate-800 rounded-2xl shadow-md px-2 py-3 sm:px-2 sm:py-5">
                            <div class="grid text-center"
                                :class="filteredClubModules.length === 4 ? 'grid-cols-4' : 'grid-cols-3'">
                                <div v-for="(module, index) in filteredClubModules" :key="index"
                                    class="flex flex-col items-center gap-2">
                                    <div class="text-[#D72D36] dark:text-red-400 rounded-md bg-[#FBEAEB] dark:bg-[#D72D36]/20 p-3 sm:p-4 cursor-pointer relative"
                                        @click="handleModuleClick(module)">
                                        <component :is="module.icon" class="w-5 h-5 sm:w-6 sm:h-6" />
                                        <!-- Notification Badge -->
                                        <div v-if="module.key === 'notification' && hasUnreadNotifications"
                                            class="absolute -bottom-1 -right-1 w-5 h-5 bg-white dark:bg-slate-800 rounded-full flex items-center justify-center animate-bounce-subtle shadow-sm">
                                            <div class="w-3.5 h-3.5 bg-[#D72D36] rounded-full"></div>
                                        </div>
                                    </div>
                                    <div class="text-xs sm:text-sm text-[#3E414C] dark:text-slate-300 text-center px-1">{{ module.label }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="max-w-3xl mx-auto" v-if="hasAnyRole(['admin', 'secretary'])">
                        <div class="bg-white dark:bg-[#161F33] border border-gray-100 dark:border-slate-800 rounded-2xl shadow-md p-3 sm:p-4 md:p-6">
                            <div class="flex items-center gap-2 mb-4 sm:mb-6">
                                <p class="uppercase font-bold text-[#838799] dark:text-slate-400 text-xs sm:text-sm">Yêu cầu tham gia</p>
                                <span class="w-1 h-1 rounded-full bg-[#3E414C] dark:bg-slate-500"></span>
                                <span class="font-bold text-[#D72D36] dark:text-red-400 text-xs sm:text-sm">({{ joiningRequests.length }})</span>
                            </div>

                            <div v-if="joiningRequests.length > 0" class="space-y-4 sm:space-y-6">
                                <template v-for="(request, index) in joiningRequests" :key="request.id">
                                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 sm:gap-2">
                                        <div class="flex items-center space-x-3 sm:space-x-4">
                                            <img :src="request.user.avatar_url" alt="Avatar"
                                                class="w-10 h-10 sm:w-12 sm:h-12 rounded-full object-cover border border-gray-100 dark:border-slate-700" />
                                            <div>
                                                <h4 class="font-bold text-[#3E414C] dark:text-slate-100 text-sm sm:text-base">{{ request.user.full_name
                                                    }}</h4>
                                                <p class="text-xs text-[#838799] dark:text-slate-400 mt-1">
                                                    Trình {{
                                                        Number(request.user?.sports?.[0]?.scores?.vndupr_score).toFixed(1) }}
                                                    {{ request.message ? `• ${request.message}` : '' }}
                                                </p>
                                            </div>
                                        </div>
                                        <div class="flex items-center space-x-3">
                                            <button
                                                class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-[#D72D36] flex items-center justify-center hover:bg-[#c4252e] transition-colors"
                                                @click="rejectJoinRequest(request.id)">
                                                <XMarkIcon class="w-4 h-4 sm:w-5 sm:h-5 text-white" stroke-width="2.5" />
                                            </button>
                                            <button
                                                class="w-9 h-9 sm:w-10 sm:h-10 rounded-full bg-[#00B377] flex items-center justify-center hover:bg-[#00a16b] transition-colors"
                                                @click="approveJoinRequest(request.id)">
                                                <CheckIcon class="w-4 h-4 sm:w-5 sm:h-5 text-white" stroke-width="2.5" />
                                            </button>
                                        </div>
                                    </div>
                                    <div v-if="index < joiningRequests.length - 1" class="h-px bg-gray-100 dark:bg-slate-800"></div>
                                </template>
                            </div>
                            <div v-else class="p-3 sm:p-4 text-center">
                                <p class="text-sm sm:text-base text-[#838799] dark:text-slate-400">Hiện chưa có yêu cầu tham gia nào</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Notification Modal -->
            <ClubNotificationModal v-model="isNotificationModalOpen" :notifications="notifications"
                :meta="notificationMeta" :is-loading-more="isLoadingMoreNotifications"
                :is-admin-or-staff="hasAnyRole(['admin', 'manager', 'secretary'])"
                :can-pin-more="pinnedNotifications.length < MAX_PINNED_NOTIFICATIONS"
                @close="closeNotification"
                @load-more="loadMoreNotifications" @mark-as-read="markAsRead" @mark-all-as-read="markAllAsRead"
                @unpin="handleUnpinNotification" @pin="handlePinNotification" @create="handleCreateNotification"
                @click-notification="handleNotificationClick" />

            <!-- Notification Detail Modal -->
            <ClubNotificationDetailModal v-model="isDetailModalOpen" :notification="selectedNotification"
                :is-admin="hasAnyRole(['admin', 'manager', 'secretary'])"
                :is-updating="isUpdatingNotification"
                :notification-types="notificationType"
                @unpin="handleUnpinNotification" @pin="handlePinNotification"
                @update="handleUpdateNotification" @delete="handleDeleteNotificationAsk" />

            <!-- Activity Schedule Modal -->
            <ClubActivityModal :is-open="isActivityModalOpen" :thumbnail="Thumbnail"
                :upcoming-activities="upcomingActivities" :history-activities="historyActivities"
                :next-match="nextMatch" :countdown="countdownText"
                :is-loading-activities="isLoadingMoreActivities"
                :has-more-activities="currentActivityPage < (activitiesMeta?.last_page ?? 1)"
                @close="closeActivityModal"
                @edit="handleEditActivity" @click-card="(item) => goToContentDetail(item)" @register="handleRegisterActivity"
                @cancel-join="handleCancelJoinActivity" @self-absent="handleSelfAbsentActivity" @check-in="handleSelfCheckInActivity"
                @load-more-activities="handleLoadMoreActivities" />

            <!-- Edit Club Modal -->
            <ClubEditModal v-model="isEditModalOpen" :club="club" :is-loading="isUpdatingClub"
                @save="handleUpdateClub" />

            <!-- Zalo Modal -->
            <ClubZaloModal v-model="isZaloModalOpen" :club="club" :is-loading="isUpdatingZalo"
                @save="handleUpdateZalo" />

            <!-- Create Notification Modal -->
            <ClubCreateNotificationModal v-model="isCreateNotificationModalOpen" :club="club"
                :is-loading="isCreatingNotification" @create="handleCreateNotificationSubmit"
                :notification-type="notificationType" />

            <DeleteConfirmationModal v-model="isDeleteModalOpen" title="Xoá câu lạc bộ"
                message="Bạn có chắc chắn muốn xoá câu lạc bộ này? Thao tác này không thể hoàn tác."
                confirmButtonText="Xoá ngay" @confirm="confirmDeleteClub" />

            <DeleteConfirmationModal v-model="isRequestDeleteModalOpen" title="Đề nghị xoá câu lạc bộ"
                message="Chỉ quản trị viên hệ thống mới có thể xoá CLB. Bạn muốn gửi đề nghị xoá CLB này tới quản trị viên hệ thống?"
                confirmButtonText="Gửi đề nghị" @confirm="confirmRequestDeleteClub" />

            <ClubTransferModal v-model="isTransferModalOpen" :club-id="clubId" :is-submitting="isSubmittingTransfer"
                @confirm="handleTransferConfirm" />

            <!-- Unpin Confirmation Modal -->
            <DeleteConfirmationModal v-model="isUnpinModalOpen" title="Bỏ ghim thông báo"
                message="Bạn muốn bỏ ghim thông báo này?" confirmButtonText="Bỏ ghim"
                @confirm="confirmUnpinNotification" />

            <!-- Pin Confirmation Modal -->
            <DeleteConfirmationModal v-model="isPinModalOpen" title="Ghim thông báo"
                message="Bạn muốn ghim thông báo này? (Tối đa 3 thông báo được ghim)" confirmButtonText="Ghim ngay"
                confirmButtonClass="!bg-[#00B377] hover:!bg-[#009664]"
                @confirm="confirmPinNotification" />

            <!-- Delete Notification Confirmation Modal -->
            <DeleteConfirmationModal v-model="isDeleteNotificationModalOpen" title="Xoá thông báo"
                message="Bạn có chắc chắn muốn xoá thông báo này? Thao tác này không thể hoàn tác."
                confirmButtonText="Xoá ngay" @confirm="confirmDeleteNotification" />

            <!-- Zalo QR Modal -->
            <Transition name="modal">
                <div v-if="isZaloQRModalOpen" class="fixed inset-0 z-[10000] flex items-center justify-center">
                    <Transition name="backdrop">
                        <div v-if="isZaloQRModalOpen" class="absolute inset-0 bg-black/50 backdrop-blur-sm"
                            @click="isZaloQRModalOpen = false"></div>
                    </Transition>
                    <Transition name="modal-content">
                        <div v-if="isZaloQRModalOpen"
                            class="relative bg-white rounded-2xl shadow-2xl p-4 sm:p-5 md:p-6 max-w-md w-full mx-4 z-10">
                            <div class="flex items-center justify-between mb-3 sm:mb-4">
                                <h3 class="text-lg sm:text-xl font-bold text-[#3E414C]">Mã QR nhóm Zalo</h3>
                                <button @click="isZaloQRModalOpen = false"
                                    class="text-gray-400 hover:text-gray-600 transition-colors">
                                    <XMarkIcon class="w-5 h-5 sm:w-6 sm:h-6" />
                                </button>
                            </div>
                            <div class="flex flex-col items-center">
                                <img :src="club.profile?.qr_code_image_url" alt="Zalo QR Code"
                                    class="w-48 h-48 sm:w-56 sm:h-56 md:w-64 md:h-64 object-contain rounded-lg border border-gray-200" />
                                <p class="text-xs sm:text-sm text-[#838799] mt-3 sm:mt-4 text-center">Quét mã QR để tham gia nhóm Zalo của
                                    câu lạc bộ
                                </p>
                            </div>
                        </div>
                    </Transition>
                </div>
            </Transition>

            <!-- Zalo Link Confirmation Modal -->
            <Transition name="modal">
                <div v-if="isZaloLinkConfirmModalOpen" class="fixed inset-0 z-[10000] flex items-center justify-center">
                    <Transition name="backdrop">
                        <div v-if="isZaloLinkConfirmModalOpen" class="absolute inset-0 bg-black/50 backdrop-blur-sm"
                            @click="isZaloLinkConfirmModalOpen = false"></div>
                    </Transition>
                    <Transition name="modal-content">
                        <div v-if="isZaloLinkConfirmModalOpen"
                            class="relative bg-white rounded-2xl shadow-2xl p-6 max-w-md w-full mx-4 z-10">
                            <div class="flex items-center justify-between mb-4">
                                <h3 class="text-xl font-bold text-[#3E414C]">Mở nhóm Zalo</h3>
                                <button @click="isZaloLinkConfirmModalOpen = false"
                                    class="text-gray-400 hover:text-gray-600 transition-colors">
                                    <XMarkIcon class="w-6 h-6" />
                                </button>
                            </div>
                            <div class="mb-6">
                                <p class="text-[#838799] text-center">Bạn có muốn mở nhóm Zalo của câu lạc bộ không?</p>
                            </div>
                            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 sm:gap-3">
                                <button @click="isZaloLinkConfirmModalOpen = false"
                                    class="w-full sm:flex-1 px-4 py-2 sm:px-4 sm:py-2.5 rounded-lg border border-gray-300 text-[#3E414C] font-medium text-sm sm:text-base hover:bg-gray-50 transition-colors">
                                    Hủy
                                </button>
                                <button @click="confirmOpenZaloLink"
                                    class="w-full sm:flex-1 px-4 py-2 sm:px-4 sm:py-2.5 rounded-lg bg-[#D72D36] text-white font-medium text-sm sm:text-base hover:bg-[#c4252e] transition-colors">
                                    Xác nhận
                                </button>
                            </div>
                        </div>
                    </Transition>
                </div>
            </Transition>

            <!-- Footer -->
            <div v-if="club.profile?.footer || club.footer" class="mt-8 pt-6 pb-4 border-t border-gray-100 text-center font-bold text-[#838799] text-sm w-full">
                <p class="whitespace-pre-line leading-relaxed">{{ club.profile?.footer || club.footer }}</p>
            </div>
        </template>
    </div>
    <InviteGroup v-model="showInviteModal" :data="inviteGroupData" :clubs="clubs" :active-scope="activeScope"
        :search-query="searchQuery" :current-club-id="selectedClub"
        :is-loading-more="isLoadingMoreInvite" :has-more="hasMoreInvite" @update:searchQuery="onSearchChange"
        @change-scope="onScopeChange" @change-club="onClubChange"
        @invite="handleInviteAction" @load-more="loadMoreInviteUsers" title="Mời thành viên" />
    <ClubReportModal v-model="isReportModalOpen" :is-loading="isReportingClub" @submit="submitClubReport" />
    <PromotionModal
        v-model="isPromotionModalOpen"
        promotable-type="club"
        :promotable-id="Number(clubId)"
        @success="toast.success('Đã gửi quảng bá thành công')"
    />
    <ClubGuestsModal
        v-model="isGuestsModalOpen"
        :club-id="Number(clubId)"
        :can-manage="canManageGuests"
        @refresh="getClubDetail"
    />
</template>

<script setup>
import Background from '@/assets/images/club-default-thumbnail.svg?url'
import InviteGroup from '@/components/molecules/InviteGroup.vue'
import Thumbnail from "@/assets/images/dashboard-bg.svg?url";
import {
    ArrowLeftIcon,
    ShareIcon,
    EllipsisVerticalIcon,
    MapPinIcon,
    PlusIcon,
    BellIcon,
    BellAlertIcon,
    BellSlashIcon,
    ArrowLeftOnRectangleIcon,
    InformationCircleIcon,
    XMarkIcon,
    CheckIcon,
    TrashIcon,
    ArrowRightOnRectangleIcon,
    CalendarDaysIcon,
    TrophyIcon,
    BoltIcon,
} from '@heroicons/vue/24/outline'
import CampaignIcon from "@/assets/images/campaign.svg";
import { useRouter, useRoute } from 'vue-router'
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import VerifyIcon from "@/assets/images/verify-icon.svg";
import Button from '@/components/atoms/Button.vue';
import MessageIcon from "@/assets/images/message.svg";
import ChangeCircleIcon from "@/assets/images/change_circle.svg";
import CompareArrowsIcon from "@/assets/images/compare_arrows.svg";
import EditNoteIcon from "@/assets/images/edit_note.svg";
import ZaloIcon from "@/assets/images/zalo.svg";
import ActivityScheduleCard from '@/components/molecules/ActivityScheduleCard.vue';
import NotificationCard from '@/components/molecules/NotificationCard.vue';
import ClubInfoTabs from '@/components/organisms/ClubInfoTabs.vue';
import ClubEditModal from '@/components/organisms/ClubEditModal.vue';
import ClubZaloModal from '@/components/organisms/ClubZaloModal.vue';
import ClubNotificationModal from '@/components/organisms/ClubNotificationModal.vue';
import ClubNotificationDetailModal from '@/components/organisms/ClubNotificationDetailModal.vue';
import { CLUB_STATS, CLUB_MODULES } from '@/data/club/index.js';
import * as ClubService from '@/service/club.js'
import { useChatStore } from '@/store/chat.js'
import { toast } from 'vue3-toastify';
import { useUserStore } from '@/store/auth'
import { storeToRefs } from 'pinia'
import ClubActivityModal from '@/components/organisms/ClubActivityModal.vue';
import ClubCreateNotificationModal from '@/components/organisms/ClubCreateNotificationModal.vue';
import ClubTransferModal from '@/components/organisms/ClubTransferModal.vue';
import DeleteConfirmationModal from '@/components/molecules/DeleteConfirmationModal.vue';
import dayjs from 'dayjs'
import 'dayjs/locale/vi'
import ClubDetailSkeleton from '@/components/molecules/ClubDetailSkeleton.vue';
import UserPlusIcon from '@/assets/images/group_add_member.svg';
import { UserGroupIcon } from '@heroicons/vue/24/outline'
import ClubGuestsModal from '@/components/pages/club/partials/ClubGuestsModal.vue'
import debounce from 'lodash.debounce'
import { getVietnameseDay } from '@/composables/formatedDate'
import { getRoleName } from '@/helpers/role'
import ClubReportModal from '@/components/organisms/ClubReportModal.vue'
import PromotionModal from '@/components/organisms/PromotionModal.vue'

dayjs.locale('vi')

const router = useRouter()
const route = useRoute()
const clubStats = CLUB_STATS;
const clubModules = CLUB_MODULES;
const isMenuOpen = ref(false)
const isChangeClubOpen = ref(false)
const isNotificationModalOpen = ref(false)
const isActivityModalOpen = ref(false)
const isEditModalOpen = ref(false)
const isZaloModalOpen = ref(false)
const isCreateNotificationModalOpen = ref(false)
const isDetailModalOpen = ref(false)
const isDeleteModalOpen = ref(false)
const isTransferModalOpen = ref(false)
const isZaloQRModalOpen = ref(false)
const isZaloLinkConfirmModalOpen = ref(false)
const isUpdatingClub = ref(false)
const isUpdatingZalo = ref(false)
const isCreatingNotification = ref(false)
const isUpdatingNotification = ref(false)
const isSubmittingTransfer = ref(false)
const isUnpinModalOpen = ref(false)
const isPinModalOpen = ref(false)
const isGuestsModalOpen = ref(false)
const openGuestsModal = () => {
    isGuestsModalOpen.value = true
    isMenuOpen.value = false
    isChangeClubOpen.value = false
}
const isDeleteNotificationModalOpen = ref(false)
const isCreateActivityMenuOpen = ref(false)
const notificationToUnpin = ref(null)
const notificationToPin = ref(null)
const notificationToDelete = ref(null)
const isUpdatingIntro = ref(false)
const club = ref([]);
const clubId = ref(route.params.id);
const userStore = useUserStore()
const { getUser } = storeToRefs(userStore)
const chatStore = useChatStore()
const notifications = ref([])
const pinnedNotifications = ref([])
const notificationMeta = ref({})
const currentNotificationPage = ref(1)
const notificationPerPage = ref(15)
const isLoadingMoreNotifications = ref(false)
const myClubs = ref([])
const activities = ref([])
const upcomingActivities = ref([])
const historyActivities = ref([])
const activitiesMeta = ref({})
const currentActivityPage = ref(1)
const isLoadingMoreActivities = ref(false)
const activityPerPage = ref(20)
const fund = ref([])
const notificationType = ref([])
const hasFetchedLeaderboard = ref(false)
const showInviteModal = ref(false)
const clubs = ref([])
const selectedClub = ref(null);
const activeScope = ref('all');
const searchQuery = ref('');
const inviteGroupData = ref([]);
const invitePage = ref(1)
const isLoadingMoreInvite = ref(false)
const hasMoreInvite = ref(true)
const userLatitude = ref(null);
const userLongitude = ref(null);
const currentRadius = ref(10);
const topThree = ref([])
const leaderboard = ref([])
const leaderboardMeta = ref({})
const leaderboardFilters = ref({
    page: 1,
    per_page: 10
})
const isInitialLoading = ref(true)
const isLeaderboardLoading = ref(false)
const joiningRequests = ref([])
const selectedNotification = ref(null)
const currentTime = ref(dayjs())
let timeInterval = null

const nextMatch = computed(() => {
    const now = currentTime.value

    const match = activities.value
        .filter(a => a.status !== 'cancelled' && a.status !== 'completed' && dayjs(a.end_time || dayjs(a.start_time).add(2, 'hour')).isAfter(now))
        .sort((a, b) =>
            dayjs(a.start_time).diff(dayjs(b.start_time))
        )

    return match[0] || null
})

const countdownText = computed(() => {
    if (!nextMatch.value) return ''

    const now = currentTime.value
    const start = dayjs(nextMatch.value.start_time)
    const diff = start.diff(now)

    if (diff <= 0) {
        return 'Đang diễn ra'
    }

    const hours = Math.floor(diff / (1000 * 60 * 60))
    const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60))
    const seconds = Math.floor((diff % (1000 * 60)) / 1000)

    const formattedMinutes = minutes.toString().padStart(2, '0')
    const formattedSeconds = seconds.toString().padStart(2, '0')

    if (hours > 0) {
        return `${hours.toString().padStart(2, '0')}:${formattedMinutes}:${formattedSeconds}`
    }
    return `${formattedMinutes}:${formattedSeconds}`
})

const isReportModalOpen = ref(false)
const isReportingClub = ref(false)
const isRequestDeleteModalOpen = ref(false)
const isPromotionModalOpen = ref(false)

const isAppAdmin = computed(() => {
    return getUser.value?.role === 'admin' || Boolean(getUser.value?.is_super_admin)
})

const currentUserMember = computed(() => {
    return club.value?.members?.find(member => member.user_id === getUser.value.id) || null
})

const hasAnyRole = (roles = []) => {
    return roles.includes(currentUserMember.value?.role)
}

const currentUserRole = computed(() => {
    return currentUserMember.value?.role || null
})

const canManageGuests = computed(() => {
    return hasAnyRole(['admin', 'manager', 'secretary'])
})

const adminCount = computed(() => {
    return club.value?.members?.filter(member => member.role === 'admin').length || 0
})

const inviteMembers = async () => {
    invitePage.value = 1
    hasMoreInvite.value = true
    searchQuery.value = ''
    activeScope.value = 'all'
    await getInviteGroupData()
    showInviteModal.value = true
}

const getMyClubs = async () => {
    if (!hasAnyRole(['admin', 'secretary', 'manager', 'manager'])) {
        return
    }
    try {
        const response = await ClubService.myClubs();
        myClubs.value = response || [];
        clubs.value = response || [];

        if (clubs.value.length === 0) {
            selectedClub.value = null;
        } else {
            selectedClub.value = clubs.value[0].id;
        }
    } catch (e) {
        clubs.value = [];
        selectedClub.value = null;
    }
};

const statsAdmin = computed(() => {
    return [
        {
            label: 'Số thành viên',
            value: club.value?.quantity_members ?? 0,
            unit: 'người'
        },
        {
            label: 'Người theo dõi',
            value: club.value?.followers_count ?? 0,
            unit: 'người'
        },
        {
            label: 'Khoảng trình',
            value: club.value?.score_range ?? '-',
            unit: ''
        }
    ]
})

const handleCampaign = () => {
    isPromotionModalOpen.value = true
}

const statsValue = computed(() => {
    const sl = club.value?.skill_level
    const levelStr = sl && sl.min != null && sl.max != null ? (sl.min === sl.max ? `${sl.min}` : `${sl.min} - ${sl.max}`) : '-'
    return {
        members: club.value?.quantity_members ?? 0,
        level: levelStr,
        price: club.value?.rank ?? '-'
    }
});

const filteredClubModules = computed(() => {
    return clubModules.filter(module => {
        if (module.key === 'chat') {
            return club.value?.profile?.qr_zalo_enabled || club.value?.profile?.zalo_link_enabled
        }
        return true
    })
})

const hasUnreadNotifications = computed(() => {
    return notifications.value.some(n => !n.is_read_by_me) || pinnedNotifications.value.some(n => !n.is_read_by_me)
})

const toggleMenu = () => {
    isMenuOpen.value = !isMenuOpen.value
    if (isMenuOpen.value) {
        isChangeClubOpen.value = false
    }
}

const toggleChangeClub = () => {
    isChangeClubOpen.value = !isChangeClubOpen.value
    if (isChangeClubOpen.value) {
        isMenuOpen.value = false
    }
}

const closeMenu = () => {
    isMenuOpen.value = false
    isChangeClubOpen.value = false
}

const closeChangeClub = () => {
    isChangeClubOpen.value = false
}

const changeClub = (item) => {
    isChangeClubOpen.value = false
    router.push({ name: 'club-detail', params: { id: item.id } })
}

const shareClub = async () => {
    const isMobile = /iPhone|iPad|iPod|Android/i.test(navigator.userAgent);
    if (isMobile && navigator.share) {
        try {
            await navigator.share({
                title: club.value?.name,
                text: `Tham gia câu lạc bộ ${club.value?.name}`,
                url: window.location.href,
            });
        } catch (error) {
            console.error('Lỗi khi chia sẻ:', error);
        }
    } else {
        try {
            await navigator.clipboard.writeText(window.location.href);
            toast.success('Đã sao chép link câu lạc bộ');
        } catch (error) {
            console.error('Lỗi khi sao chép:', error);
            toast.error('Không thể sao chép link');
        }
    }
}

const openNotification = () => {
    isNotificationModalOpen.value = true
}

const openEditModal = () => {
    isEditModalOpen.value = true
}

const openZaloModal = () => {
    isZaloModalOpen.value = true
}

const openTransferModal = () => {
    isTransferModalOpen.value = true
}

watch(
    () => [
        isNotificationModalOpen.value,
        isEditModalOpen.value,
        isZaloModalOpen.value,
        isTransferModalOpen.value,
        isTransferModalOpen.value,
        isUnpinModalOpen.value,
        isPinModalOpen.value,
        isDetailModalOpen.value,
        isReportModalOpen.value,
        isDeleteModalOpen.value,
        isRequestDeleteModalOpen.value,
    ],
    (values) => {
        if (values.some(v => v)) {
            closeMenu()
            closeChangeClub()
        }
    }
)

const closeNotification = () => {
    isNotificationModalOpen.value = false
}

const openActivityModal = () => {
    isActivityModalOpen.value = true
    loadModalActivities()
}

const closeActivityModal = () => {
    isActivityModalOpen.value = false
}

const openClubChat = async () => {
    if (is_joined.value) {
        try {
            await chatStore.openGroupChat('club', Number(clubId.value))
            return
        } catch (err) {
            console.error(err)
            toast.error(err?.response?.data?.message || 'Không thể mở phòng chat CLB')
            return
        }
    }
    // Priority: zalo_link_enabled > qr_zalo_enabled
    if (club.value?.profile?.zalo_link_enabled && club.value?.profile?.zalo_link) {
        // Show confirmation modal before redirecting to Zalo
        isZaloLinkConfirmModalOpen.value = true
    } else if (club.value?.profile?.qr_zalo_enabled && club.value?.profile?.qr_code_image_url) {
        // Show QR modal
        isZaloQRModalOpen.value = true
    } else {
        toast.info('Bạn cần là thành viên CLB để tham gia nhóm trò chuyện')
    }
}

const handleModuleClick = (module) => {
    if (module.key === 'schedule') {
        if (!hasAnyRole(['admin', 'manager', 'secretary'])) {
            toast.warning('Bạn không có quyền thực hiện chức năng này')
            return
        }
        router.push({ name: 'club-create-activity', params: { id: clubId.value } })
    } else if (module.key === 'notification') {
        openNotification()
    } else if (module.key === 'chat') {
        openClubChat()
    } else if (module.key === 'fund') {
        router.push({ name: 'club-fund', params: { id: clubId.value } })
    }
}

const handleCreateNotification = async () => {
    await getNotificationType()
    isCreateNotificationModalOpen.value = true
    isNotificationModalOpen.value = false
}

const handleNotificationClick = (notification) => {
    selectedNotification.value = notification
    isDetailModalOpen.value = true
}

const handleCreateNotificationSubmit = async (data) => {
    isCreatingNotification.value = true
    try {
        const formData = new FormData()
        formData.append('title', data.title)
        formData.append('content', data.content)
        formData.append('club_notification_type_id', data.club_notification_type_id)
        formData.append('is_pinned', data.is_pinned)
        formData.append('status', data.status)
        if (Array.isArray(data.user_ids)) {
            data.user_ids.forEach(id => {
                formData.append('user_ids[]', id)
            })
        } else {
            formData.append('user_ids[]', data.user_ids)
        }

        if (data.attachment) {
            formData.append('attachment', data.attachment)
        }

        await ClubService.createNotification(clubId.value, formData)
        await getClubNotification()
        await getPinnedNotifications()
        isCreateNotificationModalOpen.value = false
        toast.success('Tạo thông báo thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi tạo thông báo')
    } finally {
        isCreatingNotification.value = false
    }
}

const handleUpdateNotification = async (data) => {
    isUpdatingNotification.value = true
    try {
        const formData = new FormData()
        formData.append('title', data.title)
        formData.append('content', data.content || '')
        if (data.club_notification_type_id) {
            formData.append('club_notification_type_id', data.club_notification_type_id)
        }
        if (data.attachment) {
            formData.append('attachment', data.attachment)
        }
        await ClubService.updateNotification(clubId.value, data.id, formData)
        await getClubNotification()
        await getPinnedNotifications()
        // Update selectedNotification to reflect changes in view mode
        const updated = notifications.value.find(n => n.id === data.id) ||
            pinnedNotifications.value.find(n => n.id === data.id)
        if (updated) selectedNotification.value = updated
        toast.success('Cập nhật thông báo thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật thông báo')
    } finally {
        isUpdatingNotification.value = false
    }
}

const handleDeleteNotificationAsk = (id) => {
    notificationToDelete.value = id
    isDeleteNotificationModalOpen.value = true
}

const confirmDeleteNotification = async () => {
    try {
        await ClubService.deleteNotification(clubId.value, notificationToDelete.value)
        await getClubNotification()
        await getPinnedNotifications()
        isDeleteNotificationModalOpen.value = false
        isDetailModalOpen.value = false // close detail modal if it's open
        toast.success('Xoá thông báo thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi xoá thông báo')
    }
}

const getNotificationType = async () => {
    try {
        const types = await ClubService.getNotificationType(clubId.value)
        notificationType.value = Array.isArray(types) ? types : []
    } catch (error) {
        console.error('Error fetching notification types:', error)
        notificationType.value = []
        toast.error(error.response?.data?.message || 'Không thể tải danh sách loại thông báo')
    }
}

const handleEditActivity = (activity) => {
    if (activity?.itemType === 'tournament') {
        router.push({ name: 'edit-tournament', params: { id: activity.id } })
        return
    }
    if (activity?.itemType === 'mini_tournament') {
        router.push({ name: 'edit-mini-tournament', params: { id: activity.id } })
        return
    }
    router.push({
        name: 'club-activity-edit',
        params: { id: clubId.value, activityId: activity.id }
    })
}

const toggleCreateActivityMenu = () => {
    isCreateActivityMenuOpen.value = !isCreateActivityMenuOpen.value
}

const goToCreate = (kind) => {
    isCreateActivityMenuOpen.value = false
    if (kind === 'activity') {
        router.push({ name: 'club-create-activity', params: { id: clubId.value } })
    } else if (kind === 'mini_tournament') {
        router.push({ name: 'create-mini-tournament', query: { club_id: clubId.value } })
    } else if (kind === 'tournament') {
        router.push({ name: 'create-tournament', query: { club_id: clubId.value } })
    }
}

const goToContentDetail = (rawItem, data) => {
    const type = rawItem?.itemType || rawItem?.type || data?.itemType || data?.type

    if (type === 'activity') {
        const id = data?.id ?? rawItem?.id
        router.push({
            name: 'club-detail-activity',
            params: { id: clubId.value, activityId: id }
        })
    } else if (type === 'mini_tournament') {
        const id = data?.id ?? rawItem?.id
        router.push({
            name: 'mini-tournament-detail',
            params: { id }
        })
    } else if (type === 'tournament') {
        const id = data?.id ?? rawItem?.id
        router.push({
            name: 'tournament-detail',
            params: { id }
        })
    }
}

const formatActivityTime = (start, end) => {
    if (!start) return ''
    const startObj = dayjs(start)
    if (!startObj.isValid()) return ''
    if (!end) return startObj.format('HH:mm')
    const endObj = dayjs(end)
    if (!endObj.isValid() || startObj.isSame(endObj)) {
        return startObj.format('HH:mm')
    }
    if (!startObj.isSame(endObj, 'day')) {
        return `${startObj.format('DD/MM HH:mm')} - ${endObj.format('DD/MM HH:mm')}`
    }
    const startHm = startObj.format('HH:mm')
    const endHm = endObj.format('HH:mm')
    return startHm === endHm ? startHm : `${startHm} - ${endHm}`
}

const formatActivity = (rawItem, data) => {
    const item = data || rawItem
    const itemType = rawItem?.type || item.type || 'activity'
    const isTournamentItem = itemType === 'tournament' || itemType === 'mini_tournament'
    const userId = getUser.value?.id

    const startTime = item.start_time || item.start_date || item.starts_at
    const endTime = item.end_time || item.end_date || item.ends_at || startTime

    const isCancelled = item.status === 'cancelled' || item.status === 'canceled' || item.status === 'finished' || item.status === 4
    const isCompleted = item.status === 'completed' || item.status === 3 || (endTime && dayjs().isAfter(dayjs(endTime))) || isCancelled

    const participantsList = Array.isArray(item.participants) ? item.participants : []
    const userParticipant = participantsList.find(p => p.user_id === userId || p.id === userId)
    const isRegistered = !!userParticipant

    let registrationStatus = 'none'
    if (!isTournamentItem && userParticipant) {
        if (userParticipant.status === 'pending') {
            registrationStatus = 'pending'
        } else if (userParticipant.status === 'attended') {
            registrationStatus = 'attended'
        } else if (userParticipant.status === 'accepted' || userParticipant.is_confirmed || !userParticipant.status) {
            registrationStatus = 'accepted'
        }
    }

    // Determine type (border color)
    let type = 'danger' // Default to red (not registered)
    if (isCompleted) {
        type = 'secondary' // Gray
    } else if (isRegistered) {
        type = 'primary' // Blue (registered/pending)
    }

    const isPrivate = item.is_private === true || item.is_public === false

    // Determine status badge (colors) - ActivityScheduleCard & ActivitySmallCard
    let status = isPrivate ? 'private' : 'open'
    if (isCancelled) status = 'cancelled'
    else if (isCompleted) status = 'completed'

    // Determine statusText (label) - ActivitySmallCard & updated ActivityScheduleCard
    let statusText = isPrivate ? 'Riêng tư' : (item.status_text || 'Công khai')
    if (isCancelled) statusText = 'Đã hủy'
    else if (isCompleted) statusText = 'Hoàn tất'

    // Determine button text
    let buttonText = isTournamentItem ? 'Xem chi tiết' : 'Đăng ký'
    if (isCompleted) {
        buttonText = isCancelled ? 'Đã hủy' : 'Đã xong'
    } else if (!isTournamentItem) {
        if (registrationStatus === 'attended') {
            buttonText = 'Đã check-in'
        } else if (isRegistered) {
            buttonText = registrationStatus === 'pending' ? 'Đang chờ duyệt' : 'Check-in ngay'
        }
    }

    const currentCount = item.participants_count ?? item.current_participants_count ?? item.registered_count ?? (participantsList.length > 0 ? participantsList.length : 0)
    const maxCount = item.max_participants ?? item.max_players ?? item.max_teams ?? '∞'

    const title = item.title || item.name || 'Hoạt động CLB'
    const locationName = item.location || item.competition_location?.name || item.competition_location?.address || ''

    return {
        ...item,
        id: item.id,
        itemType,
        title,
        day: startTime ? getVietnameseDay(startTime) : '',
        date: startTime ? dayjs(startTime).format('DD') : '',
        time: formatActivityTime(startTime, endTime),
        participants: `${currentCount}/${maxCount}`,
        status,
        statusText,
        buttonText,
        type,
        disabled: isCompleted,
        isCreator: (item.created_by?.id || item.created_by) === userId,
        address: locationName,
        location: locationName,
        participants_list: participantsList,
        result: isCompleted ? (locationName ? `Địa điểm: ${locationName}` : null) : null,
        registrationStatus
    }
}

const getClubDetail = async () => {
    try {
        const response = await ClubService.clubDetail(clubId.value)
        club.value = response
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin câu lạc bộ')
    }
}

const handleUpdateIntro = async (newDescription) => {
    isUpdatingIntro.value = true
    try {
        const formData = new FormData()
        formData.append('description', newDescription)

        await ClubService.updateClub(clubId.value, formData)
        await getClubDetail()
        toast.success('Cập nhật giới thiệu thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật giới thiệu')
    } finally {
        isUpdatingIntro.value = false
    }
}

const handleUpdateRules = async (rules) => {
    isUpdatingIntro.value = true
    try {
        const formData = new FormData()
        formData.append('rules', rules)

        await ClubService.updateClub(clubId.value, formData)
        await getClubDetail()
        toast.success('Cập nhật nội quy thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật nội quy')
    } finally {
        isUpdatingIntro.value = false
    }
}

const handleUpdateSchedule = async (scheduleText) => {
    isUpdatingIntro.value = true
    try {
        const formData = new FormData()
        formData.append('recurring_schedule_text', scheduleText)

        await ClubService.updateClub(clubId.value, formData)
        await getClubDetail()
        toast.success('Cập nhật lịch sinh hoạt thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật lịch sinh hoạt')
    } finally {
        isUpdatingIntro.value = false
    }
}

const handleUpdateClub = async (data) => {
    isUpdatingClub.value = true
    try {
        const formData = new FormData()
        Object.keys(data).forEach(key => {
            if (data[key] !== null && data[key] !== undefined) {
                if (key === 'cover_file' && data[key]) {
                    formData.append('cover_image_url', data[key])
                } else if (key === 'logo_file' && data[key]) {
                    formData.append('logo_url', data[key])
                } else if (!['cover_image_url', 'logo_url', 'cover_file', 'logo_file'].includes(key)) {
                    formData.append(key, data[key])
                }
            }
        })

        await ClubService.updateClub(clubId.value, formData)
        await getClubDetail()
        isEditModalOpen.value = false
        toast.success('Cập nhật thông tin CLB thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật thông tin')
    } finally {
        isUpdatingClub.value = false
    }
}

const handleUpdateZalo = async (data) => {
    isUpdatingZalo.value = true
    try {
        const formData = new FormData()
        formData.append('zalo_link_enabled', data.zalo_link_enabled ? '1' : '0')
        formData.append('zalo_link', data.zalo_link || '')
        formData.append('qr_zalo_enabled', data.qr_zalo_enabled ? '1' : '0')

        if (data.qr_code_image_url instanceof File) {
            formData.append('qr_code_image_url', data.qr_code_image_url)
        }

        await ClubService.updateClub(clubId.value, formData)
        await getClubDetail()
        isZaloModalOpen.value = false
        toast.success('Cập nhật thông tin Zalo thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi cập nhật thông tin')
    } finally {
        isUpdatingZalo.value = false
    }
}

const joinClubRequest = async () => {
    try {
        await ClubService.joinRequest(clubId.value)
        await getClubDetail(clubId.value)
        toast.success('Yêu cầu tham gia đã được gửi thành công')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi gửi yêu cầu tham gia')
    }
}

const cancelJoinRequest = async () => {
    try {
        await ClubService.cancelJoinRequest(clubId.value)
        await getClubDetail(clubId.value)
        toast.success('Đã huỷ yêu cầu tham gia')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi huỷ yêu cầu tham gia')
    }
}

const isFollowingLoading = ref(false)

const followClub = async () => {
    if (isFollowingLoading.value) return
    isFollowingLoading.value = true
    try {
        await ClubService.followClub(clubId.value)
        await getClubDetail(clubId.value)
        toast.success('Đã theo dõi CLB')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể theo dõi CLB')
    } finally {
        isFollowingLoading.value = false
    }
}

const unfollowClub = async () => {
    if (isFollowingLoading.value) return
    isFollowingLoading.value = true
    try {
        await ClubService.unfollowClub(clubId.value)
        await getClubDetail(clubId.value)
        toast.success('Đã bỏ theo dõi CLB')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể bỏ theo dõi CLB')
    } finally {
        isFollowingLoading.value = false
    }
}

const leaveClub = async () => {
    try {
        await ClubService.leaveClub(clubId.value)
        await getClubDetail(clubId.value)
        isMenuOpen.value = false
        toast.success('Đã rời câu lạc bộ')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi rời câu lạc bộ')
    }
}

const getClubNotification = async (append = false) => {
    if (append) {
        isLoadingMoreNotifications.value = true
    }
    try {
        const response = await ClubService.clubNotification(clubId.value, {
            page: currentNotificationPage.value,
            per_page: notificationPerPage.value,
            status: 'sent'
        })
        if (append) {
            notifications.value = [...notifications.value, ...response.data.notifications]
        } else {
            notifications.value = response.data.notifications
        }
        notificationMeta.value = response.meta
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin thông báo')
    } finally {
        isLoadingMoreNotifications.value = false
    }
}

const loadMoreNotifications = async () => {
    if (currentNotificationPage.value < (notificationMeta.value?.last_page ?? 1)) {
        currentNotificationPage.value++
        await getClubNotification(true)
    }
}

const getPinnedNotifications = async () => {
    try {
        const response = await ClubService.clubNotification(clubId.value, {
            is_pinned: true,
            status: 'sent',
            per_page: 10
        })
        pinnedNotifications.value = response.data.notifications
    } catch (error) {
        console.error('Error fetching pinned notifications:', error)
    }
}

const markAsRead = async (notificationId) => {
    try {
        await ClubService.markAsRead(clubId.value, notificationId)
        await Promise.all([
            getClubNotification(),
            getPinnedNotifications()
        ])
        if (selectedNotification.value && selectedNotification.value.id === notificationId) {
            selectedNotification.value = { ...selectedNotification.value, is_read_by_me: true }
        }
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi đánh dấu thông báo đã đọc')
    }
}

const markAllAsRead = async () => {
    try {
        await ClubService.markAllAsRead(clubId.value)
        currentNotificationPage.value = 1
        await Promise.all([
            getClubNotification(),
            getPinnedNotifications()
        ])
        toast.success('Đánh dấu tất cả thông báo đã đọc')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi đánh dấu tất cả thông báo đã đọc')
    }
}

const handleUnpinNotification = (notificationId) => {
    if (!hasAnyRole(['admin', 'manager', 'secretary'])) return
    notificationToUnpin.value = notificationId
    isUnpinModalOpen.value = true
}

const confirmUnpinNotification = async () => {
    if (!notificationToUnpin.value) return
    try {
        await ClubService.togglePin(clubId.value, notificationToUnpin.value)
        const unpinnedId = notificationToUnpin.value
        await Promise.all([
            getClubNotification(),
            getPinnedNotifications()
        ])
        if (selectedNotification.value && selectedNotification.value.id === unpinnedId) {
            selectedNotification.value = { ...selectedNotification.value, is_pinned: false }
        }
        toast.success('Đã gỡ ghim thông báo')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi gỡ ghim thông báo')
    } finally {
        notificationToUnpin.value = null
    }
}

const MAX_PINNED_NOTIFICATIONS = 3

const handlePinNotification = (notificationId) => {
    if (!hasAnyRole(['admin', 'manager', 'secretary'])) return
    const pinnedCount = notifications.value.filter(n => n.is_pinned).length
    if (pinnedCount >= MAX_PINNED_NOTIFICATIONS) {
        toast.error('Đã đạt giới hạn ghim thông báo. Vui lòng gỡ bớt thông báo ghim trước khi ghim thêm.')
        return
    }
    notificationToPin.value = notificationId
    isPinModalOpen.value = true
}

const confirmPinNotification = async () => {
    if (!notificationToPin.value) return
    try {
        await ClubService.togglePin(clubId.value, notificationToPin.value)
        const pinnedId = notificationToPin.value
        await Promise.all([
            getClubNotification(),
            getPinnedNotifications()
        ])
        if (selectedNotification.value && selectedNotification.value.id === pinnedId) {
            selectedNotification.value = { ...selectedNotification.value, is_pinned: true }
        }
        toast.success('Đã ghim thông báo')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi ghim thông báo')
    } finally {
        notificationToPin.value = null
    }
}

const deleteClub = () => {
    closeMenu()
    isDeleteModalOpen.value = true
}

const openRequestDeleteClub = () => {
    closeMenu()
    isRequestDeleteModalOpen.value = true
}

const confirmRequestDeleteClub = async () => {
    try {
        await ClubService.reportClub(clubId.value, {
            reason_type: 'other',
            reason: 'Đề nghị xoá CLB từ quản trị viên CLB',
        })
        toast.success('Đã gửi đề nghị xoá câu lạc bộ tới quản trị viên hệ thống')
        isRequestDeleteModalOpen.value = false
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể gửi đề nghị xoá câu lạc bộ')
    }
}

const is_joined = computed(() => {
    return club.value?.members?.some(member => member.user_id === getUser.value.id && member.status == 'active') ?? false
})

const isRecruitmentClosed = computed(() => {
    return club.value?.recruitment_status === 'closed'
})

const goBack = () => {
    router.back()
}

const isActivityItemEnded = (formatted) => {
    // BE đã trả `is_completed` cho mini_tournament/tournament.
    // Activity chưa có field này → fallback suy từ status đã derive trong formatActivity
    // ('cancelled' | 'completed' do status string/int hoặc end_time < now).
    if (typeof formatted?.is_completed === 'boolean') return formatted.is_completed
    return formatted?.status === 'cancelled' || formatted?.status === 'completed'
}

const formatActivityItem = (rawItem) => formatActivity(rawItem, rawItem?.data)

const splitActivities = (rawItems) => {
    const upcoming = []
    const history = []
    for (const raw of rawItems) {
        const formatted = formatActivityItem(raw)
        if (isActivityItemEnded(formatted)) {
            history.push(formatted)
        } else {
            upcoming.push(formatted)
        }
    }
    return { upcoming, history }
}

const getClubActivities = async () => {
    try {
        const response = await ClubService.getClubActivities(clubId.value, {
            page: 1,
            per_page: activityPerPage.value,
        })
        const activitiesList = response.data?.items || []
        const allFormatted = activitiesList.map(formatActivityItem)
        activities.value = allFormatted.filter((f) => !isActivityItemEnded(f)).slice(0, 5)
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin hoạt động')
    }
}

const loadModalActivities = async (append = false) => {
    if (append) {
        isLoadingMoreActivities.value = true
    } else {
        currentActivityPage.value = 1
    }
    try {
        const response = await ClubService.getClubActivities(clubId.value, {
            page: currentActivityPage.value,
            per_page: activityPerPage.value,
        })
        const activitiesList = response.data?.items || []
        const { upcoming, history } = splitActivities(activitiesList)
        if (append) {
            upcomingActivities.value = [...upcomingActivities.value, ...upcoming]
            historyActivities.value = [...historyActivities.value, ...history]
        } else {
            upcomingActivities.value = upcoming
            historyActivities.value = history
        }
        activitiesMeta.value = response.meta
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy danh sách hoạt động')
    } finally {
        isLoadingMoreActivities.value = false
    }
}

const handleLoadMoreActivities = async () => {
    if (currentActivityPage.value < (activitiesMeta.value?.last_page ?? 1)) {
        currentActivityPage.value++
        await loadModalActivities(true)
    }
}

const getClubLeaderBoard = async () => {
    isLeaderboardLoading.value = true
    try {
        const response = await ClubService.getClubLeaderBoard(clubId.value, {
            per_page: leaderboardFilters.value.per_page,
            page: leaderboardFilters.value.page,
        })

        const allData = response.data.leaderboard

        if (leaderboardFilters.value.page === 1) {
            topThree.value = allData.slice(0, 3)
            leaderboard.value = allData.slice(3)
        } else {
            leaderboard.value = allData
        }

        leaderboardMeta.value = response.meta
        hasFetchedLeaderboard.value = true
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin xếp hạng')
    } finally {
        isLeaderboardLoading.value = false
    }
}

const getClubJoiningRequests = async () => {
    if (!hasAnyRole(['admin', 'secretary'])) {
        isInitialLoading.value = false
        return
    }
    try {
        const response = await ClubService.joiningRequests(clubId.value)
        joiningRequests.value = response.data
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin yêu cầu tham gia')
    }
}

const approveJoinRequest = async (requestId) => {
    try {
        await ClubService.approveJoinRequest(clubId.value, requestId)
        await getClubJoiningRequests()
        toast.success('Đã duyệt yêu cầu tham gia')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi duyệt yêu cầu tham gia')
    }
}

const rejectJoinRequest = async (requestId) => {
    try {
        await ClubService.rejectJoinRequest(clubId.value, requestId)
        await getClubJoiningRequests()
        toast.success('Đã từ chối yêu cầu tham gia')
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi từ chối yêu cầu tham gia')
    }
}

const handleLeaderboardPageChange = (page) => {
    leaderboardFilters.value.page = page
    getClubLeaderBoard()
}

const getFund = async () => {
    try {
        const response = await ClubService.getFund(clubId.value)
        fund.value = response.data
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi lấy thông tin quỹ')
    }
}

const handleTabChange = (tabId) => {
    if (tabId === 'ranking' && !hasFetchedLeaderboard.value) {
        getClubLeaderBoard()
    }
}

const loadAllData = async () => {
    isInitialLoading.value = true
    try {
        await getClubDetail()
        await Promise.all([
            getClubNotification(),
            getPinnedNotifications(),
            getClubActivities(),
            getClubJoiningRequests(),
            getFund(),
            getMyClubs()
        ])
    } finally {
        isInitialLoading.value = false
    }
}


const confirmDeleteClub = async () => {
    try {
        await ClubService.deleteClub(clubId.value)
        toast.success('Xoá câu lạc bộ thành công')
        router.push({ name: 'club' })
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi xoá câu lạc bộ')
    }
}

const handleTransferConfirm = async (transferToUserId) => {
    isSubmittingTransfer.value = true
    try {
        await ClubService.leaveClub(clubId.value, {
            transfer_to_user_id: transferToUserId
        })
        toast.success('Nhượng câu lạc bộ và rời đi thành công')
        isTransferModalOpen.value = false
        router.push({ name: 'club' })
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi nhượng câu lạc bộ')
    } finally {
        isSubmittingTransfer.value = false
    }
}

watch(() => route.params.id, (newId) => {
    if (newId && newId !== clubId.value) {
        clubId.value = newId
        hasFetchedLeaderboard.value = false
        loadAllData()
    }
})

const acceptJoinClubInvitation = async () => {
    try {
        await ClubService.acceptInvite(clubId.value)
        toast.success('Bạn đã tham gia CLB thành công')
        await getClubDetail()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi chấp nhận lời mời')
    }
}

const rejectJoinClubInvitation = async () => {
    try {
        await ClubService.declineInvite(clubId.value)
        toast.success('Đã từ chối lời mời tham gia CLB')
        await getClubDetail()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Có lỗi xảy ra khi từ chối lời mời')
    }
}

const confirmOpenZaloLink = () => {
    if (club.value?.profile?.zalo_link) {
        window.open(club.value.profile.zalo_link, '_blank')
        isZaloLinkConfirmModalOpen.value = false
    }
}

const getInviteGroupData = async ({ loadMore = false } = {}) => {
    if (activeScope.value === 'club' && !selectedClub.value) {
        inviteGroupData.value = []
        return
    }

    if (isLoadingMoreInvite.value) return

    if (!loadMore) {
        invitePage.value = 1
        hasMoreInvite.value = true
    }

    if (!hasMoreInvite.value) return

    isLoadingMoreInvite.value = true

    const payload = {
        scope: activeScope.value,
        per_page: 20,
        page: invitePage.value,
        club_id: clubId.value,
        ...(activeScope.value === 'club' ? { source_club_id: selectedClub.value } : {}),
        ...(activeScope.value === 'area'
            ? {
                lat: userLatitude.value,
                lng: userLongitude.value,
                radius: currentRadius.value
            }
            : {}),
        ...(searchQuery.value ? { search: searchQuery.value } : {})
    }

    try {
        const resp = await ClubService.getClubCandidates(payload)
        const newData = resp?.data?.result || []

        if (loadMore) {
            if (inviteGroupData.value?.result) {
                inviteGroupData.value.result.push(...newData)
            }
        } else {
            inviteGroupData.value = resp?.data
        }

        if (newData.length < 20) {
            hasMoreInvite.value = false
        } else {
            invitePage.value++
        }
    } catch (e) {
        if (!loadMore) {
            inviteGroupData.value = []
        }
    } finally {
        isLoadingMoreInvite.value = false
    }
}

const onSearchChange = debounce(async (query) => {
    searchQuery.value = query
    await getInviteGroupData({ loadMore: false })
}, 300)

const onScopeChange = async (scope) => {
    activeScope.value = scope

    if (scope === 'area') {
        await initializeUserLocation()
    }

    await getInviteGroupData({ loadMore: false })
}

const onClubChange = async (clubId) => {
    selectedClub.value = clubId
    await getInviteGroupData({ loadMore: false })
}

const onRadiusChange = debounce(async (radius) => {
    currentRadius.value = radius
    await getInviteGroupData({ loadMore: false })
}, 300)

const loadMoreInviteUsers = async () => {
    await getInviteGroupData({ loadMore: true })
}


const initializeUserLocation = async () => {
    if (getUser.value?.latitude && getUser.value?.longitude) {
        userLatitude.value = getUser.value.latitude;
        userLongitude.value = getUser.value.longitude;
    } else {
        try {
            const position = await new Promise((resolve, reject) => {
                navigator.geolocation.getCurrentPosition(resolve, reject);
            });
            userLatitude.value = position.coords.latitude;
            userLongitude.value = position.coords.longitude;
        } catch (error) {
            toast.error('Không thể lấy vị trí hiện tại. Vui lòng cho phép truy cập vị trí.');
            userLatitude.value = null;
            userLongitude.value = null;
        }
    }
};

const handleInviteAction = async (user) => {
    try {
        await ClubService.inviteMember(clubId.value, { user_id: user.id })
        toast.success(`Đã gửi lời mời đến ${user.name}`)
        // Update local state to show invited
        if (inviteGroupData.value?.result) {
            const index = inviteGroupData.value.result.findIndex(u => u.id === user.id)
            if (index !== -1) {
                inviteGroupData.value.result[index].invited = true
            }
        }
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể gửi lời mời')
    }
}

const refreshActivityData = async () => {
    await getClubActivities()
    if (isActivityModalOpen.value) {
        await loadModalActivities()
    }
}

const handleRegisterActivity = async (activity) => {
    if (activity?.itemType === 'tournament') {
        router.push({ name: 'tournament-detail', params: { id: activity.id } })
        return
    }
    if (activity?.itemType === 'mini_tournament') {
        router.push({ name: 'mini-tournament-detail', params: { id: activity.id } })
        return
    }
    try {
        await ClubService.joinActivityRequest(clubId.value, activity.id)
        toast.success('Đã gửi yêu cầu tham gia thành công')
        await refreshActivityData()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể gửi yêu cầu tham gia')
    }
}

const handleCancelJoinActivity = async (activity) => {
    const userId = getUser.value.id
    const userParticipant = activity.participants_list?.find(p => p.user_id === userId)
    if (!userParticipant) return

    try {
        await ClubService.cancelActivityJoinRequest(clubId.value, activity.id, userParticipant.id)
        toast.success('Đã hủy yêu cầu tham gia')
        await refreshActivityData()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể hủy yêu cầu tham gia')
    }
}

const handleSelfCheckInActivity = async (arg1, arg2) => {
    // If arg1 is an object (activity), or arg2 is undefined, use clubId.value
    const finalClubId = (arg2 !== undefined && typeof arg1 !== 'object') ? arg1 : clubId.value
    const finalActivityId = (arg2 !== undefined) ? arg2 : (arg1?.id || arg1)

    if (!finalClubId || !finalActivityId) {
        toast.error('Thiếu thông tin câu lạc bộ hoặc hoạt động')
        return
    }

    try {
        await ClubService.selfCheckinActivity(finalClubId, finalActivityId)
        toast.success('Đã check-in thành công')
        await refreshActivityData()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể check-in')
    }
}

const handleSelfAbsentActivity = async (arg1, arg2) => {
    const finalClubId = (arg2 !== undefined && typeof arg1 !== 'object') ? arg1 : clubId.value
    const finalActivityId = (arg2 !== undefined) ? arg2 : (arg1?.id || arg1)

    if (!finalClubId || !finalActivityId) {
        toast.error('Thiếu thông tin câu lạc bộ hoặc hoạt động')
        return
    }

    try {
        await ClubService.selfAbsentActivity(finalClubId, finalActivityId)
        toast.success('Đã báo vắng thành công')
        await refreshActivityData()
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể báo vắng')
    }
}

const handleReportClub = () => {
    isReportModalOpen.value = true
}

const submitClubReport = async (data) => {
    isReportingClub.value = true
    try {
        await ClubService.reportClub(clubId.value, data)
        toast.success('Báo cáo CLB thành công')
        isReportModalOpen.value = false
    } catch (error) {
        toast.error(error.response?.data?.message || 'Không thể báo cáo CLB')
    } finally {
        isReportingClub.value = false
    }
}

onMounted(async () => {
    if (!clubId.value) {
        isInitialLoading.value = false;
        return;
    }
    await loadAllData()

    timeInterval = setInterval(() => {
        currentTime.value = dayjs()
    }, 1000)

    // Always load notification types in background so they are ready for edit modal
    getNotificationType()

    if (route.query.showNotifications) {
        openNotification()
    }
})

onBeforeUnmount(() => {
    if (timeInterval) clearInterval(timeInterval)
})

watch(() => route.query.showNotifications, (newVal) => {
    if (newVal) {
        openNotification()
    }
})
</script>
<style scoped>
.bg-club-default {
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    background-color: #000;
    min-height: 286px;
}

.custom-scrollbar::-webkit-scrollbar {
    width: 6px;
}

.custom-scrollbar::-webkit-scrollbar-track {
    background: transparent;
}

.custom-scrollbar::-webkit-scrollbar-thumb {
    background-color: #E5E7EB;
    border-radius: 20px;
}

/* Modal animations */
.modal-enter-active,
.modal-leave-active {
    transition: opacity 0.3s ease;
}

.modal-enter-from,
.modal-leave-to {
    opacity: 0;
}

/* Backdrop animations */
.backdrop-enter-active,
.backdrop-leave-active {
    transition: opacity 0.3s ease;
}

.backdrop-enter-from,
.backdrop-leave-to {
    opacity: 0;
}

/* Modal content animations */
.modal-content-enter-active {
    animation: modal-scale-in 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.modal-content-leave-active {
    animation: modal-scale-out 0.2s ease-in;
}

@keyframes modal-scale-in {
    from {
        opacity: 0;
        transform: scale(0.9) translateY(-20px);
    }

    to {
        opacity: 1;
        transform: scale(1) translateY(0);
    }
}

@keyframes modal-scale-out {
    from {
        opacity: 1;
        transform: scale(1) translateY(0);
    }

    to {
        opacity: 0;
        transform: scale(0.9) translateY(-20px);
    }
}

@keyframes bounce-subtle {
    0%, 100% {
        transform: translateY(0);
    }
    50% {
        transform: translateY(-2px);
    }
}

.animate-bounce-subtle {
    animation: bounce-subtle 1s infinite ease-in-out;
}
</style>
