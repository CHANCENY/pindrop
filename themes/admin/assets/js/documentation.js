class Documentation {

    /**
     * Init the documentation script
     * @param {HTMLElement} sidebar 
     * @param {HTMLElement} topbar 
     * @param {HTMLElement} contentArea 
     */
    constructor(sidebar, topbar, contentArea) {

        this.linksGroups = {};

        const detailsElement = sidebar.querySelectorAll("details");
        if (detailsElement.length > 0) {
            detailsElement.forEach((detail) => {
                if (detail.dataset?.category) {
                    const anchors = detail.querySelectorAll("a");
                    if (anchors.length > 0) {
                        anchors.forEach((anchor) => {
                            if (anchor.dataset?.docname) {
                                if (!this.linksGroups[detail.dataset.category]) {
                                    this.linksGroups[detail.dataset.category] = [];
                                }

                                anchor.addEventListener('click', async (e) => {
                                    this.#_navigateListenerHandler(e,
                                        detail.dataset.category,
                                        anchor.dataset.docname,
                                        anchor);
                                })
                                this.linksGroups[detail.dataset.category].push({
                                    groupId: detail.dataset.category,
                                    anchorId: anchor.dataset.docname,
                                    element: anchor
                                });
                            }
                        })
                    }
                }
            })
        }

        this.contentArea = contentArea;
        this.topbar = topbar;
    }

    /**
     * Handling sidebar link clicks.    
     * @param {PointerEvent} e 
     * @param {String} groupId 
     * @param {String} docname 
     * @param {HTMLElement} element 
     */
    async #_navigateListenerHandler(e, groupId, docname, element) {
        e.preventDefault();

        const content = await this.#_getDocNameContent(groupId, docname);

        Object.values(this.linksGroups).forEach((object) => {
            object.forEach((single)=>{
                if (single?.element) {
                single.element.classList.remove('active');
            }
            })
        });

        element.classList.add('active');
        this.contentArea.innerHTML = content.body;
        this.topbar.querySelector("#documentation-topbar-title").textContent = content.title;
        this.#_bindContentLinks(groupId);

    }

    /**
  * Get page content
  * @param {String} groupId 
  * @param {String} docname 
  * @returns {Promise<{body: string, title: string}>}
  */
    async #_getDocNameContent(groupId, docname) {
        const params = new URLSearchParams({ groupId, docname });
        const response = await fetch(`/admin/help/center/documentation?${params.toString()}`);

        if (!response.ok) {
            throw new Error(`Failed to load documentation: ${response.status} ${response.statusText}`);
        }

        const result = await response.text();

        // Parse the HTML string safely into a virtual document
        const parser = new DOMParser();
        const doc = parser.parseFromString(result, 'text/html');
        const h1Element = doc.querySelector('h1');
        if (h1Element) {
            doc.querySelector('h1').remove();
        }

        return {
            body: doc.body.innerHTML.trim(),
            title: h1Element ? h1Element.textContent.trim() : docname,
        };
    }

    #_bindContentLinks(groupId) {
        const links = this.contentArea.querySelectorAll("a");
        if (links.length > 0) {
            links.forEach((link) => {
                const href = link.href;
                console.log(href)
                if (href.includes("#")) {

                    const name = href.slice(href.indexOf('#') + 1, href.length);

                    const params = new URLSearchParams({
                        groupId,
                        docname: name,
                        type: 'deep'
                    });

                    link.href = "/admin/help/center/documentation/deep/seek?" + params.toString();
                    link.setAttribute('data-dialog-type', 'modal');
                    link.setAttribute('data-link-system-path', link.href);
                    link.setAttribute('data-dialog-options', JSON.stringify({
                        width: 1000,
                        options: [
                            {
                                name: 'documentation-modal'
                            }
                        ]
                    }));
                    link.classList.add('use-ajax')
                }
            });
            this.behaviour.scanModalLinks();
        }
    }

    /**
     * 
     * @param {Behaviour} behaviour 
     */
    setBehavior(behaviour) {
        this.behaviour = behaviour;
    }

    loadFirstPage() {
        let first = Object.values(this.linksGroups)[0] ?? [];
        first = first ? first[0] : null;
        if (first) {
            first.element.click();
        }
        console.log(first)
    }

}

export default Documentation;