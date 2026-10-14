export const teleprompterExamples = [
    {
        id: 'town-hall',
        name: 'Town hall remarks',
        body: `# Town hall remarks

Good morning, and thank you for being here.

I want to start with what we shipped last month, then talk about what is next, and leave time for questions.

Last month we closed the queue work, the meeting takeaways, and the first version of live displays.

None of that was flashy. It was the kind of work that makes the rest of the product feel solid.

This month we are trying something new: a teleprompter that follows along as you speak.

You can load a text file or markdown, tap Next if you want control, or turn on Listen and let it scroll with you.

If it misses a line, tap Back. You are always in charge of the highlight.

We are going to keep it simple on purpose. Large type, a quiet background, and as little chrome as we can get away with.

I will stop there. What questions do you have?
`,
    },
    {
        id: 'product-demo',
        name: 'Product demo',
        body: `# Product demo

Welcome in. I am going to walk through a short demo, then we can try it on your copy.

First, load the script. A markdown file, a pasted note, or a document you already have in RichBot.

The teleprompter splits on blank lines and headings, so Next moves a paragraph, not a single word.

When you are ready, tap Listen.

Speak a little slower than usual. The highlight should stay on the line you are reading, then ease forward as you go.

If you ad-lib, it will wait. It looks a short way ahead, but it will not jump backwards unless you tap Back.

Font size is on the top bar. Make it as large as you need for a camera or a confidence monitor.

That is the whole product. Load copy, read, and let the page follow.
`,
    },
];
