<!--
	Accueil d'un utilisateur connecté (identite-1) : salutation et liste des
	tests, point de départ du travail. L'état de l'instance est au pied de la page.
-->
<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '../stores/auth'
import TestsView from './TestsView.vue'

const { t } = useI18n()
const auth = useAuthStore()
</script>

<template>
	<p v-if="auth.user">
		{{ t('auth.welcome', { name: auth.user.name }) }}
	</p>
	<TestsView />
</template>
