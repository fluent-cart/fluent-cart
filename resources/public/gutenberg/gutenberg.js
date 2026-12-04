window.addEventListener("load", (event) => {
    if (typeof wp !== "undefined" && wp.editPost) {
        wp.editPost.initializeEditor(
            "gutenberg-editor",
            "fluent-products",
            window.post_id,
            window.gutenSettings,
            window.gutenContext
        );

        // Listen to editor changes
        wp.data.subscribe(() => {
            const content = wp.data.select("core/editor").getEditedPostContent();
            window.parent.postMessage(
                {
                    type: 'gutenbergContentChanged',
                    content: content
                },
                window.location.origin
            );
        });
    }else{
    }
});
