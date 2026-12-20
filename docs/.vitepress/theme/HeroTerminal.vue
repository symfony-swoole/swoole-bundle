<!-- The landing page's picture: installing the bundle and starting the server, as a terminal shows it. -->
<template>
    <div class="terminal" aria-label="Installing the bundle and starting the server">
        <div class="bar"><span></span><span></span><span></span></div>
        <pre><span class="prompt">$</span> composer require swoole-bundle/swoole-bundle
<span class="prompt">$</span> bin/console swoole:server:run

 <span class="ok">[OK]</span> Swoole HTTP Server started on http://0.0.0.0:9501
</pre>
    </div>
</template>

<style scoped>
.terminal {
    /* above the glow the theme draws behind the hero's picture */
    position: relative;
    z-index: 1;
    width: min(100%, 520px);
    border: 1px solid rgba(255, 255, 255, 0.08);
    border-radius: 12px;
    background: #16181d;
    box-shadow: 0 24px 64px rgba(0, 0, 0, 0.25);
    overflow: hidden;
    text-align: left;
}

.bar {
    display: flex;
    gap: 8px;
    padding: 12px 14px;
    background: #23262d;
}

.bar span {
    width: 12px;
    height: 12px;
    border-radius: 50%;
    background: #ff5f57;
}

.bar span:nth-child(2) {
    background: #febc2e;
}

.bar span:nth-child(3) {
    background: #28c840;
}

pre {
    margin: 0;
    padding: 20px 22px 24px;
    font-family: var(--vp-font-family-mono);
    font-size: 13px;
    line-height: 1.8;
    color: #e6e6e6;
    white-space: pre-wrap;
    word-break: break-word;
}

.prompt {
    color: #8b93a7;
    user-select: none;
}

.ok {
    color: #1a1a1a;
    background: #4ade80;
    padding: 0 4px;
}
</style>
