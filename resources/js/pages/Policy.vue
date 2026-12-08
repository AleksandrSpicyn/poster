<script setup lang="ts">
import LegalLayout from '@/layouts/LegalLayout.vue';
</script>

<template>
    <LegalLayout
        title="Poster Privacy Policy"
        related-page="terms"
        related-title="Terms of Service"
        updated="2026-12-08"
        updated-label="Updated December 8, 2026"
    >
        <p class="mt-6 leading-relaxed">
            This policy explains how Aleksandr Olegovich Spitsyn, the operator of Poster, handles information when you visit the site, work on videos,
            or connect a social account to the creator workspace.
        </p>
        <section class="mt-8">
            <h2 class="text-xl font-semibold">Using the site and workspace</h2>
            <p class="mt-3 leading-relaxed">
                Poster uses a session cookie to keep track of your visit, sign-in and account connection. If you have a workspace account, Poster
                processes your name, email address and the project materials you provide, including scripts, reference images, video files and
                captions. These records let you return to a project, assemble an episode and track releases.
            </p>
        </section>
        <section class="mt-8">
            <h2 class="text-xl font-semibold">Connecting a social account</h2>
            <p class="mt-3 leading-relaxed">
                When you connect a channel, its platform authorizes Poster to use the permissions you grant. Poster stores the encrypted credentials,
                expiry and display name with the channel. Your password stays with the platform.
            </p>
            <p class="mt-3 leading-relaxed">
                Poster reads your creator settings to show your account, available audiences and interaction options. It can also retrieve your public
                video list and the available view, like, comment and share counts for your workspace.
            </p>
        </section>
        <section class="mt-8">
            <h2 class="text-xl font-semibold">What Poster sends</h2>
            <p class="mt-3 leading-relaxed">
                For TikTok, Direct Post sends the video to the account and audience you select. If you choose the inbox option, Poster sends the video
                to your TikTok inbox for you to finish in TikTok. Connecting an account alone does not publish anything.
            </p>
            <p class="mt-3 leading-relaxed">
                When you confirm a publication, Poster sends the selected video, caption, audience, interaction choices and applicable disclosures to
                the connected platform. Poster uses the identifier it receives to check processing and show the result.
            </p>
            <p class="mt-3 leading-relaxed">
                In the production workspace, the services involved depend on the project. Generation providers receive the prompts and reference media
                needed for the selected generation. Connected publishing platforms receive the material selected for release.
            </p>
        </section>
        <section class="mt-8">
            <h2 class="text-xl font-semibold">Retention and your choices</h2>
            <p class="mt-3 leading-relaxed">
                Revoking a connection in TikTok stops future authorized access. It does not remove a video from TikTok or delete material already
                saved in your Poster workspace. Use the contact below if you also want Poster to delete data it holds about your connection.
            </p>
            <p class="mt-3 leading-relaxed">
                Poster stores publication receipts with your project history so you can check the result across sessions. Disconnecting a workspace
                channel clears its saved credentials.
            </p>
            <p class="mt-3 leading-relaxed">
                You can revoke Poster’s access in your social account settings. To remove a video already delivered to a connected platform, use its
                video controls. To request access, correction or deletion of information held by Poster, email the operator below and identify the
                account or project involved. Please omit passwords and access tokens.
            </p>
        </section>
    </LegalLayout>
</template>
