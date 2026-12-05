export class MediaImageLibrary
{
    constructor($) {
        this.image_inputs = $.querySelectorAll("input[data-type='media']");
        this.$ = $;
        this.#_bindEvents();
    }
    
    #_bindEvents() {
        
        this.image_inputs.forEach((element)=>{
            
            if (element.nodeName === 'INPUT') {
                const clone = element.cloneNode(true);
                clone.id = element.id + 'cloned';
                clone.setAttribute('data-dialog-type', 'modal');
                clone.classList.add('use-ajax');
                clone.setAttribute('data-link-system-path','/media/windows');
                clone.setAttribute('data-dialog-options','{&quot;width&quot;:auto}');
                element.replaceWith(clone);
                clone.addEventListener('click',(e)=>{
                    this.#_bindClickFileInput(e,clone);
                })
            }

        })
        
    }

    #_bindClickFileInput(e, element) {
        e.preventDefault();
    }
}