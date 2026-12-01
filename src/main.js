
let main;

/**
 * Main code block navigation
 *
 * @param item
 * @returns {boolean}
 */
function navigateCodeBlock(item)
{
    for (const link of item.parentNode.children) {
        link.classList.toggle('active', link === item);
    }
    codeBlock(item.getAttribute('href').slice(1));
    if(getMain().classList.contains("active")) {
        getMain().classList.remove("active");
    }
    return false;
}

/**
 * Open navigation on smaller screen sizes
 *
 * @param button
 */
function openNavigation(button)
{
    if(!getMain().classList.contains("active")) {
        getMain().classList.add("active");
    } else {
        getMain().classList.remove("active");
    }
    return false;
}

/**
 * Will add show class to the current code block
 *
 * @param frameId
 */
function codeBlock(frameId)
{
    const codeBlocks = document.querySelectorAll(".code-block");
    for (const block of codeBlocks) {
        block.classList.toggle('show', block.id === frameId);
    }
}


/**
 * Get the main element
 *
 * @returns {HTMLElement}
 */
function getMain()
{
    if(typeof main !== "object") {
        main = document.getElementById("main");
    }
    return main;
}
